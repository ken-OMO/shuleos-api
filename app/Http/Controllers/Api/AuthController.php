<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuthenticatedUserResource;
use App\Models\School;
use App\Models\User;
use App\Services\Auth\AccountLockoutService;
use App\Services\Auth\AuthContextService;
use App\Services\Auth\AuthenticationAuditService;
use App\Services\Auth\AuthenticationCredentialBindingService;
use App\Services\Auth\AuthenticationJwtClaims;
use App\Services\Auth\PlatformSessionService;
use App\Services\Auth\SchoolAdminActivationService;
use App\Services\Auth\SchoolLoginIdentityService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

class AuthController extends Controller
{
    public function __construct(
        private AuthContextService $authContext,
        private AccountLockoutService $accountLockout,
        private AuthenticationCredentialBindingService $credentialBinding,
        private AuthenticationAuditService $audit,
        private SchoolAdminActivationService $activation,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'username' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'max:4096'],
            'school_code' => ['nullable', 'string', 'max:100'],
            'school_id' => ['prohibited'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = app(SchoolLoginIdentityService::class)->find(
            $request->string('username')->toString(), $request->input('school_code')
        );
        if (! $this->canAttemptLogin($user) || ! Hash::check($request->string('password')->toString(), $user->password_hash)) {
            if ($user && $this->canAttemptLogin($user)) {
                $this->recordFailedAttempt($user);
            }
            $this->audit->record($request, 'authentication_login_failed', $user);

            return $this->unauthenticated();
        }

        $school = $user->school;
        if (! $school || ! $school->active || $school->is_deleted || in_array($school->lifecycle_state, ['suspended', 'locked', 'archived'], true)) {
            $this->audit->record($request, 'authentication_login_access_unavailable', $user);

            return $this->unavailable();
        }

        /*
         * Temporary first-login credentials fail closed once expired.
         *
         * Never issue a normal JWT from an expired bootstrap credential.
         */
        if ($user->temporaryPasswordExpired()) {
            $this->audit->record(
                $request,
                'authentication_temporary_password_expired',
                $user
            );

            return $this->unauthenticated();
        }

        /*
         * First-login / reset state must be completed before a normal
         * authenticated tenant session can exist.
         *
         * Phase 6A.6 establishes this JWT boundary first. The subsequent
         * activation challenge flow will replace this response with the
         * school-bound challenge details.
         */
        if ($user->requiresPasswordReset()) {
            try {
                $challenge = $this->activation->begin(
                    $user,
                    $request
                );
            } catch (ServiceUnavailableHttpException) {
                $this->audit->record(
                    $request,
                    'authentication_first_login_activation_delivery_failed',
                    $user
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Account activation is temporarily unavailable.',
                ], 503);
            } catch (\RuntimeException) {
                $this->audit->record(
                    $request,
                    'authentication_login_failed',
                    $user
                );

                return $this->unauthenticated();
            }

            $this->audit->record(
                $request,
                'authentication_first_login_activation_required',
                $user
            );

            return response()->json([
                'success' => true,
                'message' => 'Password activation is required.',
                'data' => $challenge,
            ], 202);
        }

        $issued = $this->issueSchoolToken($request, $user, true);

        if ($issued === null) {
            $this->audit->record(
                $request,
                'authentication_login_failed',
                $user
            );

            return $this->unauthenticated();
        }

        $this->audit->record(
            $request,
            'authentication_login_succeeded',
            $issued['user']
        );

        return $this->tokenResponse(
            $request,
            $issued['user'],
            $issued['token'],
            $issued['safe_user']
        );
    }

    public function verifyFirstLoginOtp(
        Request $request
    ): JsonResponse {
        $validator = Validator::make(
            $request->all(),
            [
                'challenge_id' => [
                    'required',
                    'uuid',
                ],

                'challenge_token' => [
                    'required',
                    'string',
                    'min:32',
                    'max:255',
                ],

                'otp' => [
                    'required',
                    'digits:6',
                ],
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $result = $this->activation->verifyOtp(
                $request->string(
                    'challenge_id'
                )->toString(),

                $request->string(
                    'challenge_token'
                )->toString(),

                $request->string(
                    'otp'
                )->toString(),

                $request
            );
        } catch (\RuntimeException) {
            return response()->json([
                'success' => false,
                'message' => 'Verification failed.',
            ], 401);
        }

        return response()->json([
            'success' => true,
            'message' => 'Verification successful. Password activation is required.',
            'data' => $result,
        ], 202);
    }

    public function activateFirstLogin(
        Request $request
    ): JsonResponse {
        $validator = Validator::make(
            $request->all(),
            [
                'challenge_id' => [
                    'required',
                    'uuid',
                ],

                'activation_token' => [
                    'required',
                    'string',
                    'min:32',
                    'max:255',
                ],

                'password' => [
                    'required',
                    'string',
                    'min:12',
                    'max:128',
                ],

                'password_confirmation' => [
                    'required',
                    'string',
                    'max:128',
                ],
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        if (
            ! hash_equals(
                $request->string(
                    'password'
                )->toString(),

                $request->string(
                    'password_confirmation'
                )->toString()
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => 'The given data was invalid.',
                'errors' => [
                    'password' => [
                        'The password confirmation does not match.',
                    ],
                ],
            ], 422);
        }

        try {
            $user = $this->activation->activate(
                $request->string(
                    'challenge_id'
                )->toString(),

                $request->string(
                    'activation_token'
                )->toString(),

                $request->string(
                    'password'
                )->toString(),

                $request
            );
        } catch (ValidationException $exception) {
            return response()->json([
                'success' => false,
                'message' => 'The given data was invalid.',
                'errors' => $exception->errors(),
            ], 422);
        } catch (\RuntimeException) {
            return response()->json([
                'success' => false,
                'message' => 'Activation failed.',
            ], 401);
        }

        $this->audit->record(
            $request,
            'authentication_first_login_activated',
            $user
        );

        $issued = $this->issueSchoolToken($request, $user);

        if ($issued === null) {
            return response()->json([
                'success' => false,
                'message' => 'Activation failed.',
            ], 401);
        }

        $token = $issued['token'];
        $safeUser = $issued['safe_user'];

        $tokenType = 'bearer';
        $expiresIn = (int) config(
            'jwt.ttl',
            60
        ) * 60;

        return response()->json([
            'success' => true,

            'message' => 'Account activated successfully.',

            'token' => $token,

            'token_type' => $tokenType,

            'expires_in' => $expiresIn,

            'user' => $safeUser,

            'data' => [
                'authenticated' => true,

                'activation_required' => false,

                'token' => $token,

                'token_type' => $tokenType,

                'expires_in' => $expiresIn,

                'user' => $safeUser,
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = JWTAuth::parseToken()->authenticate();
        if (! $user) {
            return $this->unauthenticated();
        }

        $safeUser = $this->safeUser($request, $user);

        return response()->json([
            'success' => true,
            'user' => $safeUser,
            'data' => ['user' => $safeUser],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        try {
            $authenticated = $request->user();

            if (! $authenticated instanceof User) {
                return $this->unauthenticated();
            }

            $token = JWTAuth::getToken();

            if ($token === null) {
                return $this->unauthenticated();
            }

            $claims = AuthenticationJwtClaims::fromUnverifiedToken(
                (string) $token
            );

            AuthenticationJwtClaims::assertValidIdentity($claims);

            JWTAuth::setToken($token)->getPayload();

            AuthenticationJwtClaims::assertMatchesUser(
                $claims,
                $authenticated
            );

            if ($authenticated->school_id === null) {
                DB::transaction(function () use (
                    $authenticated,
                    $claims,
                    $token
                ): void {
                    $user = User::query()
                        ->whereKey($authenticated->getKey())
                        ->whereNull('school_id')
                        ->lockForUpdate()
                        ->first();

                    if (! $user) {
                        throw new AuthenticationException('Unauthenticated.');
                    }

                    AuthenticationJwtClaims::assertMatchesUser(
                        $claims,
                        $user
                    );

                    $session = app(PlatformSessionService::class)
                        ->requireActive(
                            $user,
                            $claims['jti'],
                            true
                        );

                    $session->forceFill([
                        'revoked_at' => now(),
                        'revocation_reason' => 'logout',
                    ]);

                    if (! $session->save()) {
                        throw new AuthenticationException('Unauthenticated.');
                    }

                    JWTAuth::setToken($token)->invalidate(false);
                });
            } else {
                DB::transaction(function () use ($authenticated, $claims, $token): void {
                    $user = User::query()
                        ->whereKey($authenticated->getKey())
                        ->where('school_id', $authenticated->school_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    AuthenticationJwtClaims::assertMatchesUser($claims, $user);
                    JWTAuth::setToken($token)->getPayload();
                    JWTAuth::setToken($token)->invalidate(false);
                });
            }

            return response()->json([
                'success' => true,
                'message' => 'Successfully logged out',
            ]);
        } catch (Throwable) {
            return $this->unauthenticated();
        }
    }

    public function refresh(Request $request): JsonResponse
    {
        try {
            JWTAuth::unsetToken();
            JWTAuth::customClaims([]);
            JWTAuth::manager()->setRefreshFlow(false)->customClaims([]);
            JWTAuth::factory()->setRefreshFlow(false)->customClaims([])->emptyClaims();

            JWTAuth::parseToken();

            $token = JWTAuth::getToken();

            // Reject malformed claims before vendor parsing.
            $claims = AuthenticationJwtClaims::fromUnverifiedToken((string) $token);

            AuthenticationJwtClaims::assertValidIdentity($claims);

            // Verify the exact token before resolving any account.
            JWTAuth::setToken($token)->getPayload();

            $authenticated = JWTAuth::setToken($token)->authenticate();

            if (! $authenticated instanceof User) {
                return $this->unauthenticated();
            }

            AuthenticationJwtClaims::assertMatchesUser($claims, $authenticated);

            $schoolId = $authenticated->school_id;

            return DB::transaction(function () use (
                $request,
                $authenticated,
                $token,
                $claims,
                $schoolId
            ): JsonResponse {
                $school = null;

                if ($schoolId !== null) {
                    $school = School::query()
                        ->whereKey($schoolId)
                        ->lockForUpdate()
                        ->first();

                    if ($school === null) {
                        return $this->unauthenticated();
                    }
                }

                $user = User::query()
                    ->whereKey($authenticated->getKey())
                    ->where('school_id', $schoolId)
                    ->lockForUpdate()
                    ->first();

                if (! $user) {
                    return $this->unauthenticated();
                }

                AuthenticationJwtClaims::assertMatchesUser($claims, $user);

                if ($user->requiresPasswordReset()
                    || $user->temporaryPasswordExpired()) {
                    return $this->unauthenticated();
                }

                $user->setRelation('school', $school);
                $this->authContext->assertAccessible($user);

                $platformSession = null;
                $platformSessions = app(PlatformSessionService::class);

                if ($user->school_id === null) {
                    $platformSession = $platformSessions->requireActive(
                        $user,
                        $claims['jti'],
                        true
                    );
                }

                $safeUser = $this->safeUser($request, $user);
                try {
                    // Preserve only explicitly approved claims from the
                    // verified token while resetting the payload collection.
                    $refreshClaims = array_intersect_key(
                        $claims,
                        array_flip([
                            'school_id',
                            'role_id',
                            'username',
                            'auth_generation',
                            'prv',
                        ])
                    );

                    JWTAuth::customClaims($refreshClaims);

                    $newToken = JWTAuth::setToken($token)->refresh(false, true);
                } finally {
                    JWTAuth::customClaims([]);
                    JWTAuth::manager()->setRefreshFlow(false)->customClaims([]);
                    JWTAuth::factory()->setRefreshFlow(false)->customClaims([])->emptyClaims();
                }

                if ($platformSession !== null) {
                    $newClaims = AuthenticationJwtClaims::fromUnverifiedToken(
                        $newToken
                    );

                    AuthenticationJwtClaims::assertValidIdentity($newClaims);

                    JWTAuth::setToken($newToken)->getPayload();

                    AuthenticationJwtClaims::assertMatchesUser(
                        $newClaims,
                        $user
                    );

                    if ($newClaims['jti'] === $claims['jti']) {
                        throw new AuthenticationException('Unauthenticated.');
                    }

                    $platformSession->forceFill([
                        'token_jti_hash' => $platformSessions->fingerprint(
                            $newClaims['jti']
                        ),
                        'last_seen_at' => now(),
                    ]);

                    if (! $platformSession->save()) {
                        throw new AuthenticationException('Unauthenticated.');
                    }
                }

                return $this->tokenResponse($request, $user, $newToken, $safeUser);
            });
        } catch (JWTException|AuthenticationException|AuthorizationException) {
            return $this->unauthenticated();
        }
    }

    /**
     * @return array{user: User, token: string, safe_user: array}|null
     */
    private function issueSchoolToken(
        Request $request,
        User $snapshot,
        bool $recordSuccessfulLogin = false
    ): ?array {
        try {
            return DB::transaction(function () use (
                $request,
                $snapshot,
                $recordSuccessfulLogin
            ): ?array {
                if ($snapshot->school_id === null) {
                    return null;
                }

                /*
                 * Keep school availability and the authenticated account
                 * stable until the JWT and safe response are prepared.
                 */
                $school = School::query()
                    ->whereKey($snapshot->school_id)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $school
                    || ! $school->active
                    || $school->is_deleted
                    || in_array(
                        $school->lifecycle_state,
                        ['suspended', 'locked', 'archived'],
                        true
                    )
                ) {
                    return null;
                }

                $user = User::query()
                    ->whereKey($snapshot->getKey())
                    ->where('school_id', $snapshot->school_id)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $user
                    || ! $this->accountLockout->canAttempt($user)
                    || ! $this->credentialBinding->matchesSnapshot($user, $snapshot)
                    || $user->requiresPasswordReset()
                    || $user->temporaryPasswordExpired()
                ) {
                    return null;
                }

                $user->setRelation('school', $school);

                /*
                 * Resolve tenant and role access before generating a JWT.
                 * Never serialize a newly reloaded account after releasing
                 * the issuance transaction's locks.
                 */
                $safeUser = $this->safeUser($request, $user);

                if ($recordSuccessfulLogin) {
                    $authenticatedUser = $this->accountLockout
                        ->recordSuccessfulLogin($user);

                    if ($authenticatedUser === null) {
                        return null;
                    }

                    $user = $authenticatedUser;
                }

                return [
                    'user' => $user,
                    'token' => JWTAuth::fromUser($user),
                    'safe_user' => $safeUser,
                ];
            }, 3);
        } catch (AuthenticationException|AuthorizationException) {
            return null;
        }
    }

    private function tokenResponse(
        Request $request,
        User $user,
        string $token,
        ?array $safeUser = null
    ): JsonResponse {
        $safeUser ??= $this->safeUser($request, $user);
        $tokenType = 'bearer';
        $expiresIn = (int) config('jwt.ttl', 60) * 60;

        return response()->json([
            'success' => true,
            'token' => $token,
            'token_type' => $tokenType,
            'expires_in' => $expiresIn,
            'user' => $safeUser,
            'data' => [
                'user' => $safeUser,
                'token' => $token,
                'token_type' => $tokenType,
                'expires_in' => $expiresIn,
            ],
        ]);
    }

    private function safeUser(Request $request, User $user): array
    {
        return (new AuthenticatedUserResource($this->authContext->resolve($user)))->toArray($request);
    }

    private function canAttemptLogin(?User $user): bool
    {
        return $this->accountLockout->canAttempt($user);
    }

    private function recordFailedAttempt(User $user): void
    {
        $this->accountLockout->recordFailure($user);
    }

    private function unauthenticated(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
    }

    private function unavailable(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Access is unavailable.'], 403);
    }
}

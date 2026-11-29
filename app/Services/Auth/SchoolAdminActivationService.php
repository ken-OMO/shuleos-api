<?php

namespace App\Services\Auth;

use App\Mail\SchoolAdminActivationOtpMail;
use App\Models\AuthenticationChallenge;
use App\Models\School;
use App\Models\User;
use App\Services\School\RegistrationTrial;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class SchoolAdminActivationService
{
    private const CHALLENGE_TTL_MINUTES = 10;

    private const OTP_MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly AuthenticationCredentialBindingService $credentialBinding,
    ) {}

    public function begin(User $user, Request $request): array
    {
        if (! $user->school_id) {
            throw new \RuntimeException('Activation failed.');
        }

        $operation = function () use ($user, $request): array {
            $current = User::query()
                ->whereKey($user->id)
                ->where('school_id', $user->school_id)
                ->lockForUpdate()
                ->first();

            $password = $request->input('password');

            if (
                ! $current
                || ! $current->active
                || $current->is_deleted
                || $current->suspended_at
                || $current->account_locked_until?->isFuture()
                || $current->temporaryPasswordExpired()
                || ! $current->requiresPasswordReset()
                || ! $this->credentialBinding->matchesSnapshot($current, $user)
                || ! is_string($password)
                || ! Hash::check($password, $current->password_hash)
            ) {
                throw new \RuntimeException('Activation failed.');
            }

            return $this->createChallenge($current, $request);
        };

        $delivery = $user->requires_school_code
            ? app(RegistrationTrial::class)->runActivation(
                $user->school_id,
                $user->id,
                $operation
            )
            : DB::transaction($operation, 3);

        return $this->deliverChallenge(
            $delivery['user'],
            $delivery['challenge'],
            $delivery['challengeToken'],
            $delivery['otp']
        );
    }

    private function createChallenge(
        User $user,
        Request $request
    ): array {
        AuthenticationChallenge::query()
            ->where(
                'user_id',
                $user->id
            )
            ->where(
                'school_id',
                $user->school_id
            )
            ->where(
                'purpose',
                'first_login'
            )
            ->whereNull(
                'consumed_at'
            )
            ->update([
                'consumed_at' => now(),
                'updated_at' => now(),
            ]);

        if (! filled($user->email)) {
            throw new \RuntimeException(
                'Activation failed.'
            );
        }

        $challengeToken = Str::random(64);

        $otp = (string) random_int(
            100000,
            999999
        );

        $challenge = AuthenticationChallenge::create([
            'id' => (string) Str::uuid(),

            'user_id' => $user->id,

            'school_id' => $user->school_id,

            ...$this->credentialBinding->attributesFor($user),

            'otp_hash' => Hash::make(
                $otp
            ),

            'purpose' => 'first_login',

            'failed_attempts' => 0,

            'resend_count' => 0,

            'last_sent_at' => now(),

            'expires_at' => now()->addMinutes(
                self::CHALLENGE_TTL_MINUTES
            ),

            'consumed_at' => null,

            'challenge_nonce_hash' => $this->hmac(
                $challengeToken
            ),

            'ip_hash' => $this->hmac(
                (string) $request->ip()
            ),

            'user_agent_hash' => $this->hmac(
                (string) $request->userAgent()
            ),
        ]);

        return compact('user', 'challenge', 'challengeToken', 'otp');
    }

    private function deliverChallenge(
        User $user,
        AuthenticationChallenge $challenge,
        string $challengeToken,
        string $otp
    ): array {
        try {
            Mail::to(
                $user->email
            )->send(
                new SchoolAdminActivationOtpMail(
                    $otp,
                    self::CHALLENGE_TTL_MINUTES,
                    $user->school?->school_name,
                    $user->school?->school_code,
                )
            );
        } catch (\Throwable $exception) {
            /*
             * Fail closed: an undelivered challenge must not remain usable.
             */
            AuthenticationChallenge::query()
                ->whereKey($challenge->id)
                ->where('user_id', $user->id)
                ->where('school_id', $user->school_id)
                ->whereNull('consumed_at')
                ->update([
                    'consumed_at' => now(),
                    'updated_at' => now(),
                ]);

            throw new ServiceUnavailableHttpException(
                null,
                'Account activation is temporarily unavailable.',
                $exception
            );
        }

        $deliveryAccepted = DB::transaction(
            function () use ($user, $challenge): bool {
                $school = School::query()->whereKey($user->school_id)->lockForUpdate()->first();
                $current = User::query()
                    ->whereKey($user->id)
                    ->where('school_id', $user->school_id)
                    ->lockForUpdate()
                    ->first();

                $currentChallenge = AuthenticationChallenge::query()
                    ->whereKey($challenge->id)
                    ->where('user_id', $user->id)
                    ->where('school_id', $user->school_id)
                    ->lockForUpdate()
                    ->first();

                if (! $currentChallenge || $currentChallenge->isConsumed()) {
                    return false;
                }

                $eligible = $current
                    && $current->active
                    && ! $current->is_deleted
                    && ! $current->suspended_at
                    && ! $current->account_locked_until?->isFuture()
                    && ! $current->temporaryPasswordExpired()
                    && $current->requiresPasswordReset()
                    && filled($current->email)
                    && $this->credentialBinding->matchesSnapshot($current, $user)
                    && $this->credentialBinding->matches($currentChallenge, $current)
                    && $currentChallenge->purpose === 'first_login'
                    && hash_equals(
                        $challenge->challenge_nonce_hash,
                        $currentChallenge->challenge_nonce_hash
                    )
                    && hash_equals(
                        $challenge->otp_hash,
                        $currentChallenge->otp_hash
                    )
                    && ! $currentChallenge->isExpired();

                if ($eligible) {
                    $eligible = $school
                        && $school->active
                        && ! $school->is_deleted
                        && ! in_array(
                            $school->lifecycle_state,
                            ['suspended', 'locked', 'archived'],
                            true
                        );
                }

                if (! $eligible) {
                    $currentChallenge->forceFill([
                        'consumed_at' => now(),
                    ])->save();

                    return false;
                }

                return true;
            },
            3
        );

        if (! $deliveryAccepted) {
            throw new \RuntimeException('Activation failed.');
        }

        return [
            'authenticated' => false,
            'school_id' => (string) $user->school_id,

            'activation_required' => true,

            'challenge_id' => (string) $challenge->id,

            'challenge_token' => $challengeToken,

            'purpose' => 'first_login',

            'expires_in' => self::CHALLENGE_TTL_MINUTES * 60,
        ];
    }

    public function verifyOtp(
        string $challengeId,
        string $challengeToken,
        string $otp,
        Request $request
    ): array {
        $result = DB::transaction(
            function () use (
                $challengeId,
                $challengeToken,
                $otp,
                $request
            ) {
                [$user, $challenge] = AuthenticationChallengeLocks::acquire(
                    $challengeId, false, $this->lockInvitedSchool(...)
                );

                /*
                 * Challenge identity, tenancy, lifecycle and nonce must
                 * validate before any OTP attempt counter is mutated.
                 */
                if (
                    ! $challenge
                    || $challenge->school_id === null
                    || ($request->filled('school_id') && $request->input('school_id') !== $challenge->school_id)
                    || $challenge->purpose !== 'first_login'
                    || $challenge->isConsumed()
                    || $challenge->isExpired()
                    || ! hash_equals(
                        $challenge->challenge_nonce_hash,
                        $this->hmac($challengeToken)
                    )
                ) {
                    throw new \RuntimeException(
                        'Verification failed.'
                    );
                }

                if (
                    $challenge->ip_hash
                    && ! hash_equals(
                        $challenge->ip_hash,
                        $this->hmac(
                            (string) $request->ip()
                        )
                    )
                ) {
                    throw new \RuntimeException(
                        'Verification failed.'
                    );
                }

                if (
                    $challenge->user_agent_hash
                    && ! hash_equals(
                        $challenge->user_agent_hash,
                        $this->hmac(
                            (string) $request->userAgent()
                        )
                    )
                ) {
                    throw new \RuntimeException(
                        'Verification failed.'
                    );
                }

                if (
                    ! $user
                    || ! $user->active
                    || $user->is_deleted
                    || ! $user->requiresPasswordReset()
                    || $user->suspended_at
                    || ($user->account_locked_until && $user->account_locked_until->isFuture())
                    || $user->temporaryPasswordExpired()
                    || ($user->temporary_password && ! $user->temporary_password_expires_at)
                    || ! $this->credentialBinding->matches($challenge, $user)
                ) {
                    throw new \RuntimeException(
                        'Verification failed.'
                    );
                }

                /*
                 * Only a caller possessing the valid challenge nonce can
                 * advance the OTP failure counter.
                 */
                if (
                    ! Hash::check(
                        $otp,
                        $challenge->otp_hash
                    )
                ) {
                    $failedAttempts = (
                        (int) $challenge->failed_attempts
                    ) + 1;

                    $challenge->forceFill([
                        'failed_attempts' => $failedAttempts,

                        /*
                         * Exhaust the challenge after the bounded number
                         * of OTP attempts.
                         */
                        'consumed_at' => (
                            $failedAttempts >= self::OTP_MAX_ATTEMPTS
                                ? now()
                                : null
                        ),

                        'updated_at' => now(),
                    ])->save();

                    /*
                     * Return instead of throwing here so the transaction
                     * commits the failed-attempt counter.
                     */
                    return null;
                }

                $activationToken = Str::random(64);

                $challenge->forceFill([
                    'purpose' => 'activation',

                    /*
                     * Destroy usefulness of the verified OTP.
                     */
                    'otp_hash' => Hash::make(
                        Str::random(64)
                    ),

                    'challenge_nonce_hash' => $this->hmac(
                        $activationToken
                    ),

                    'failed_attempts' => 0,

                    'expires_at' => now()->addMinutes(
                        self::CHALLENGE_TTL_MINUTES
                    ),

                    'consumed_at' => null,

                    'updated_at' => now(),
                ])->save();

                return [
                    'authenticated' => false,
                    'school_id' => (string) $user->school_id,

                    'activation_required' => true,

                    'challenge_id' => (string) $challenge->id,

                    'activation_token' => $activationToken,

                    'expires_in' => self::CHALLENGE_TTL_MINUTES * 60,
                ];
            }
        );

        if ($result === null) {
            throw new \RuntimeException(
                'Verification failed.'
            );
        }

        return $result;
    }

    public function activate(
        string $challengeId,
        string $activationToken,
        string $newPassword,
        Request $request
    ): User {
        return DB::transaction(
            function () use (
                $challengeId,
                $activationToken,
                $newPassword,
                $request
            ) {
                [$user, $challenge] = AuthenticationChallengeLocks::acquire(
                    $challengeId, false, function (AuthenticationChallenge $candidate): void {
                        $this->lockInvitedSchool($candidate, lockForTrial: true);
                    }
                );

                if (
                    ! $challenge
                    || $challenge->school_id === null
                    || ($request->filled('school_id') && $request->input('school_id') !== $challenge->school_id)
                    || $challenge->purpose !== 'activation'
                    || $challenge->isConsumed()
                    || $challenge->isExpired()
                    || ! hash_equals(
                        $challenge->challenge_nonce_hash,
                        $this->hmac(
                            $activationToken
                        )
                    )
                ) {
                    throw new \RuntimeException(
                        'Activation failed.'
                    );
                }

                if (
                    $challenge->ip_hash
                    && ! hash_equals(
                        $challenge->ip_hash,
                        $this->hmac(
                            (string) $request->ip()
                        )
                    )
                ) {
                    throw new \RuntimeException(
                        'Activation failed.'
                    );
                }

                if (
                    $challenge->user_agent_hash
                    && ! hash_equals(
                        $challenge->user_agent_hash,
                        $this->hmac(
                            (string) $request->userAgent()
                        )
                    )
                ) {
                    throw new \RuntimeException(
                        'Activation failed.'
                    );
                }

                if (
                    ! $user
                    || ! $user->active
                    || $user->is_deleted
                    || ! $user->requiresPasswordReset()
                    || $user->suspended_at
                    || ($user->account_locked_until && $user->account_locked_until->isFuture())
                    || $user->temporaryPasswordExpired()
                    || ($user->temporary_password && ! $user->temporary_password_expires_at)
                    || ! $this->credentialBinding->matches($challenge, $user)
                ) {
                    throw new \RuntimeException(
                        'Activation failed.'
                    );
                }

                $validator = Validator::make(
                    [
                        'password' => $newPassword,
                    ],
                    [
                        'password' => [
                            'required',
                            'string',

                            Password::min(16)
                                ->letters()
                                ->mixedCase()
                                ->numbers()
                                ->symbols(),
                        ],
                    ]
                );

                if ($validator->fails()) {
                    throw ValidationException::withMessages(
                        $validator->errors()->toArray()
                    );
                }
                /*
                 * A permanent credential must not equal the temporary
                 * credential currently stored for this account.
                 */
                if (
                    Hash::check(
                        $newPassword,
                        $user->password_hash
                    )
                ) {
                    throw ValidationException::withMessages([
                        'password' => [
                            'The new password must be different from the temporary password.',
                        ],
                    ]);
                }

                $user->forceFill([
                    'password_hash' => Hash::make(
                        $newPassword
                    ),

                    'first_login' => false,

                    'temporary_password' => false,

                    'temporary_password_expires_at' => null,

                    'force_password_reset_at' => null,

                    'password_changed_at' => now(),

                    'activated_at' => now(),

                    'email_verified_at' => (
                        $user->email_verified_at
                        ?: now()
                    ),

                    'failed_login_attempts' => 0,

                    'account_locked_until' => null,

                    'auth_generation' => (
                        (int) $user->auth_generation
                    ) + 1,
                ])->save();

                /*
                 * Activation credential is strictly one-time.
                 */
                $challenge->forceFill([
                    'consumed_at' => now(),
                    'updated_at' => now(),
                ])->save();

                /*
                 * Consume any other unfinished first-login or activation
                 * challenge belonging to this same tenant identity.
                 */
                AuthenticationChallenge::query()
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->where(
                        'school_id',
                        $user->school_id
                    )
                    ->where(
                        'id',
                        '!=',
                        $challenge->id
                    )
                    ->whereIn(
                        'purpose',
                        [
                            'first_login',
                            'activation',
                        ]
                    )
                    ->whereNull(
                        'consumed_at'
                    )
                    ->update([
                        'consumed_at' => now(),
                        'updated_at' => now(),
                    ]);

                app(RegistrationTrial::class)->start($user);

                return $user->fresh();
            }
        );
    }

    private function lockInvitedSchool(AuthenticationChallenge $candidate, bool $lockForTrial = false): void
    {
        $schoolId = $candidate->school_id;
        $userId = $candidate->user_id;
        if ($lockForTrial) {
            // Activation can start a trial later in this transaction.
            School::query()->whereKey($schoolId)->lockForUpdate()->first();
        }

        $invited = DB::table('users as u')
            ->where('u.id', $userId)->where('u.school_id', $schoolId)
            ->where(function ($query) {
                $query->where('u.requires_school_code', true)->orWhereExists(function ($registration) {
                    $registration->selectRaw('1')->from('school_registration_requests as r')
                        ->whereColumn('r.school_id', 'u.school_id')
                        ->whereColumn('r.initial_admin_user_id', 'u.id')
                        ->where('r.status', 'approved')->whereNotNull('r.requested_package_id');
                });
            })->exists();
        if ($invited) {
            app(RegistrationTrial::class)->runActivation($schoolId, $userId, fn () => null);
        }
    }

    private function hmac(
        string $value
    ): string {
        return hash_hmac(
            'sha256',
            $value,
            (string) config(
                'app.key'
            )
        );
    }
}

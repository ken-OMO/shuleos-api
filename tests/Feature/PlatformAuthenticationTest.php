<?php

namespace Tests\Feature;

use App\Mail\PlatformLoginOtpMail;
use App\Models\AuthenticationSession;
use App\Models\User;
use App\Services\Auth\AccountLockoutService;
use App\Services\Auth\PlatformSessionService;
use App\Services\Platform\PlatformOwnerPasswordRecovery;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Contracts\Providers\JWT;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use RuntimeException;
use Tests\Support\SchoolBusinessTestDatabase;
use Tests\TestCase;

class PlatformAuthenticationTest extends TestCase
{
    use DatabaseTransactions;

    private string $platformRoleId;

    private string $schoolRoleId;

    protected function setUpTraits()
    {
        SchoolBusinessTestDatabase::assertIsolated();

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(
                random_bytes(32)
            ),

            'jwt.secret' => str_repeat(
                'platform-authentication-test-secret-',
                3
            ),

            'jwt.ttl' => 60,

            'jwt.blacklist_enabled' => true,
        ]);

        $this->platformRoleId = $this->systemRole(
            'Platform Owner'
        );

        $this->schoolRoleId = $this->systemRole(
            'School Admin'
        );
    }

    public function test_platform_otp_delivery_preserves_newer_failed_password_attempts(): void
    {
        $this->freezeSecond();

        $user = $this->platformUser();

        $user->forceFill([
            'failed_login_attempts' => 2,
            'last_failed_login' => now()->subMinute(),
            'account_locked_until' => null,
        ])->save();

        $attemptsDuringDelivery = null;
        $failedAtDuringDelivery = null;
        $deliveryReached = false;

        Mail::shouldReceive('to')
            ->once()
            ->with($user->email)
            ->andReturnSelf();

        Mail::shouldReceive('send')
            ->once()
            ->with(\Mockery::type(PlatformLoginOtpMail::class))
            ->andReturnUsing(function () use (
                $user,
                &$attemptsDuringDelivery,
                &$failedAtDuringDelivery,
                &$deliveryReached
            ) {
                $deliveryReached = true;

                $this->assertSame(
                    1,
                    DB::table('authentication_challenges')
                        ->where('user_id', $user->id)
                        ->whereNull('consumed_at')
                        ->count()
                );

                $current = $user->fresh();

                $this->assertTrue(
                    app(AccountLockoutService::class)
                        ->recordFailure($current)
                );

                $current->refresh();

                $attemptsDuringDelivery = (int) $current->failed_login_attempts;
                $failedAtDuringDelivery = $current->getRawOriginal('last_failed_login');

                return null;
            });

        $response = $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Correct#Platform99',
        ]);

        $this->assertTrue($deliveryReached);
        $this->assertNotNull($attemptsDuringDelivery);
        $this->assertGreaterThan(0, $attemptsDuringDelivery);

        $user->refresh();

        $this->assertSame(
            $attemptsDuringDelivery,
            (int) $user->failed_login_attempts
        );

        $this->assertSame(
            $failedAtDuringDelivery,
            $user->getRawOriginal('last_failed_login')
        );

        $this->assertNull($user->account_locked_until);

        $response->assertStatus(202)
            ->assertJsonMissingPath('data.token');
    }

    public function test_platform_otp_delivery_cannot_overwrite_new_account_lock(): void
    {
        $this->freezeSecond();

        $user = $this->platformUser();

        $user->forceFill([
            'failed_login_attempts' => 4,
            'last_failed_login' => now()->subMinute(),
            'account_locked_until' => null,
        ])->save();

        $lockDuringDelivery = null;
        $failedAtDuringDelivery = null;
        $deliveryReached = false;

        Mail::shouldReceive('to')
            ->once()
            ->with($user->email)
            ->andReturnSelf();

        Mail::shouldReceive('send')
            ->once()
            ->with(\Mockery::type(PlatformLoginOtpMail::class))
            ->andReturnUsing(function () use (
                $user,
                &$lockDuringDelivery,
                &$failedAtDuringDelivery,
                &$deliveryReached
            ) {
                $deliveryReached = true;

                $service = app(AccountLockoutService::class);

                for ($i = 0; $i < 5; $i++) {
                    $current = $user->fresh();

                    if (! $service->canAttempt($current)) {
                        break;
                    }

                    $this->assertTrue($service->recordFailure($current));
                }

                $current = $user->fresh();

                $this->assertSame(5, (int) $current->failed_login_attempts);
                $this->assertNotNull($current->account_locked_until);
                $this->assertTrue($current->account_locked_until->isFuture());

                $lockDuringDelivery = $current->getRawOriginal('account_locked_until');
                $failedAtDuringDelivery = $current->getRawOriginal('last_failed_login');

                return null;
            });

        $response = $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Correct#Platform99',
        ]);

        $this->assertTrue($deliveryReached);
        $this->assertNotNull($lockDuringDelivery);

        $user->refresh();

        $this->assertSame(5, (int) $user->failed_login_attempts);

        $this->assertSame(
            $lockDuringDelivery,
            $user->getRawOriginal('account_locked_until')
        );

        $this->assertSame(
            $failedAtDuringDelivery,
            $user->getRawOriginal('last_failed_login')
        );

        $response->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Authentication failed.')
            ->assertJsonMissingPath('data.challenge_token')
            ->assertJsonMissingPath('data.token');

        $this->assertSame(
            0,
            DB::table('authentication_challenges')
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->count()
        );

        $this->assertSame(
            0,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->count()
        );
    }

    public function test_platform_otp_delivery_failure_invalidates_challenge(): void
    {
        $user = $this->platformUser();

        Mail::shouldReceive('to')
            ->once()
            ->with($user->email)
            ->andReturnSelf();

        Mail::shouldReceive('send')
            ->once()
            ->with(\Mockery::type(PlatformLoginOtpMail::class))
            ->andThrow(new RuntimeException('Simulated private mail provider failure.'));

        $response = $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Correct#Platform99',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Authentication failed.')
            ->assertJsonMissingPath('data.challenge_token')
            ->assertJsonMissingPath('data.token');

        $this->assertStringNotContainsString(
            'Simulated private mail provider failure.',
            $response->getContent()
        );

        $challenge = DB::table('authentication_challenges')
            ->where('user_id', $user->id)
            ->first();

        $this->assertNotNull($challenge);
        $this->assertNotNull($challenge->consumed_at);

        $this->assertSame(
            0,
            DB::table('authentication_challenges')
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->count()
        );

        $this->assertSame(
            0,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->count()
        );
    }

    public function test_platform_normal_otp_delivery_resets_previous_failed_attempts(): void
    {
        Mail::fake();

        $user = $this->platformUser();

        $user->forceFill([
            'failed_login_attempts' => 3,
            'last_failed_login' => now()->subMinute(),
            'account_locked_until' => null,
        ])->save();

        $response = $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Correct#Platform99',
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.authenticated', false)
            ->assertJsonMissingPath('data.token');

        $user->refresh();

        $this->assertSame(0, (int) $user->failed_login_attempts);
        $this->assertNull($user->account_locked_until);

        Mail::assertSent(PlatformLoginOtpMail::class, 1);

        $this->assertSame(
            1,
            DB::table('authentication_challenges')
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->count()
        );
    }

    public function test_valid_platform_password_creates_otp_challenge_but_no_jwt(): void
    {
        [$user, $response] = $this->beginLogin();

        $response
            ->assertStatus(202)
            ->assertJsonPath(
                'success',
                true
            )
            ->assertJsonPath(
                'data.authenticated',
                false
            )
            ->assertJsonPath(
                'data.purpose',
                'first_login'
            )
            ->assertJsonMissingPath(
                'token'
            )
            ->assertJsonMissingPath(
                'data.token'
            );

        $challenge = DB::table(
            'authentication_challenges'
        )
            ->where(
                'id',
                $response->json(
                    'data.challenge_id'
                )
            )
            ->first();

        $this->assertNotNull(
            $challenge
        );

        $this->assertNull(
            $challenge->school_id
        );

        $this->assertSame(
            $user->id,
            $challenge->user_id
        );
    }

    public function test_valid_first_login_otp_requires_activation_and_still_returns_no_jwt(): void
    {
        [$user, $login, $otp] = $this->beginLoginWithOtp();

        $verify = $this->postJson(
            '/api/platform/auth/verify-otp',
            [
                'challenge_id' => $login->json(
                    'data.challenge_id'
                ),

                'challenge_token' => $login->json(
                    'data.challenge_token'
                ),

                'otp' => $otp,
            ]
        );

        $verify
            ->assertStatus(202)
            ->assertJsonPath(
                'success',
                true
            )
            ->assertJsonPath(
                'data.authenticated',
                false
            )
            ->assertJsonPath(
                'data.activation_required',
                true
            )
            ->assertJsonMissingPath(
                'token'
            )
            ->assertJsonMissingPath(
                'data.token'
            );

        $this->assertNotEmpty(
            $verify->json(
                'data.activation_token'
            )
        );

        $user->refresh();

        $this->assertNotNull(
            $user->email_verified_at
        );

        $this->assertTrue(
            $user->first_login
        );

        $challenge = DB::table(
            'authentication_challenges'
        )
            ->where(
                'id',
                $login->json(
                    'data.challenge_id'
                )
            )
            ->first();

        $this->assertSame(
            'activation',
            $challenge->purpose
        );

        $this->assertNull(
            $challenge->consumed_at
        );
    }

    public function test_wrong_otp_increments_failed_attempts(): void
    {
        [, $login] = $this->beginLoginWithOtp();

        $this->postJson(
            '/api/platform/auth/verify-otp',
            [
                'challenge_id' => $login->json(
                    'data.challenge_id'
                ),

                'challenge_token' => $login->json(
                    'data.challenge_token'
                ),

                'otp' => '000000',
            ]
        )
            ->assertUnauthorized()
            ->assertJsonPath(
                'message',
                'Verification failed.'
            );

        $challenge = DB::table(
            'authentication_challenges'
        )
            ->where(
                'id',
                $login->json(
                    'data.challenge_id'
                )
            )
            ->first();

        $this->assertSame(
            1,
            (int) $challenge->failed_attempts
        );
    }

    public function test_original_otp_and_login_challenge_token_cannot_be_reused_after_verification(): void
    {
        [, $login, $otp] = $this->beginLoginWithOtp();

        $payload = [
            'challenge_id' => $login->json(
                'data.challenge_id'
            ),

            'challenge_token' => $login->json(
                'data.challenge_token'
            ),

            'otp' => $otp,
        ];

        $this->postJson(
            '/api/platform/auth/verify-otp',
            $payload
        )->assertStatus(202);

        $this->postJson(
            '/api/platform/auth/verify-otp',
            $payload
        )
            ->assertUnauthorized()
            ->assertJsonPath(
                'message',
                'Verification failed.'
            );
    }

    public function test_activation_changes_password_and_only_then_issues_jwt_and_session(): void
    {
        [$user, $login, $otp] = $this->beginLoginWithOtp();

        $verify = $this->postJson(
            '/api/platform/auth/verify-otp',
            [
                'challenge_id' => $login->json(
                    'data.challenge_id'
                ),

                'challenge_token' => $login->json(
                    'data.challenge_token'
                ),

                'otp' => $otp,
            ]
        )->assertStatus(202);

        $newPassword = 'NewSecure#Platform84';

        $activation = $this->postJson(
            '/api/platform/auth/activate',
            [
                'challenge_id' => $verify->json(
                    'data.challenge_id'
                ),

                'activation_token' => $verify->json(
                    'data.activation_token'
                ),

                'password' => $newPassword,

                'password_confirmation' => $newPassword,
            ]
        );

        $activation
            ->assertOk()
            ->assertJsonPath(
                'success',
                true
            )
            ->assertJsonPath(
                'data.authenticated',
                true
            )
            ->assertJsonPath(
                'data.activation_required',
                false
            )
            ->assertJsonPath(
                'data.user.scope',
                'platform'
            )
            ->assertJsonPath(
                'data.user.school_id',
                null
            );

        $this->assertNotEmpty(
            $activation->json(
                'data.token'
            )
        );

        $this->assertNotEmpty(
            $activation->json(
                'data.session_id'
            )
        );

        $user->refresh();

        $this->assertFalse(
            $user->first_login
        );

        $this->assertFalse(
            $user->temporary_password
        );

        $this->assertNull(
            $user->temporary_password_expires_at
        );

        $this->assertNull(
            $user->force_password_reset_at
        );

        $this->assertNotNull(
            $user->password_changed_at
        );

        $this->assertNotNull(
            $user->activated_at
        );

        $this->assertNotNull(
            $user->email_verified_at
        );

        $this->assertTrue(
            $user->mfa_enabled
        );

        $this->assertTrue(
            Hash::check(
                $newPassword,
                $user->password_hash
            )
        );

        $this->assertDatabaseHas(
            'authentication_sessions',
            [
                'id' => $activation->json(
                    'data.session_id'
                ),

                'user_id' => $user->id,

                'school_id' => null,

                'revoked_at' => null,
            ]
        );

        $challenge = DB::table(
            'authentication_challenges'
        )
            ->where(
                'id',
                $verify->json(
                    'data.challenge_id'
                )
            )
            ->first();

        $this->assertNotNull(
            $challenge->consumed_at
        );
    }

    public function test_platform_activation_recovers_after_failed_session_issuance(): void
    {
        $this->freezeSecond();

        [$user, $login, $otp] = $this->beginLoginWithOtp();

        $verify = $this->postJson('/api/platform/auth/verify-otp', [
            'challenge_id' => $login->json('data.challenge_id'),
            'challenge_token' => $login->json('data.challenge_token'),
            'otp' => $otp,
        ])->assertStatus(202)
            ->assertJsonPath('data.authenticated', false)
            ->assertJsonPath('data.activation_required', true)
            ->assertJsonMissingPath('data.token');

        $user->refresh();

        $user->forceFill([
            'last_login' => now()->subDay(),
        ])->save();

        $user->refresh();

        $beforeGeneration = (int) $user->auth_generation;
        $beforePasswordHash = $user->password_hash;
        $beforeLastLogin = $user->getRawOriginal('last_login');
        $beforeEmailVerifiedAt = $user->getRawOriginal('email_verified_at');

        $this->assertTrue($user->first_login);
        $this->assertTrue($user->temporary_password);
        $this->assertNotNull($beforeEmailVerifiedAt);

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);

        $newPassword = 'NewSecure#Platform84';

        $payload = [
            'challenge_id' => $verify->json('data.challenge_id'),
            'activation_token' => $verify->json('data.activation_token'),
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ];

        $this->assertNotEmpty($payload['activation_token']);

        $this->assertDatabaseHas('authentication_challenges', [
            'id' => $payload['challenge_id'],
            'user_id' => $user->id,
            'purpose' => 'activation',
            'consumed_at' => null,
        ]);

        $initialTransactionLevel = DB::transactionLevel();

        $armed = true;
        $boundaryReached = false;
        $sessionIdBeforeCancellation = null;
        $activationCompletedBeforeCancellation = false;

        Event::listen(
            'eloquent.updating: '.User::class,
            function (User $candidate) use (
                $user,
                $beforeGeneration,
                $newPassword,
                &$armed,
                &$boundaryReached,
                &$sessionIdBeforeCancellation,
                &$activationCompletedBeforeCancellation
            ) {
                if (
                    ! $armed
                    || $candidate->id !== $user->id
                    || ! $candidate->isDirty('last_login')
                ) {
                    return null;
                }

                $boundaryReached = true;

                $sessionIdBeforeCancellation = DB::table('authentication_sessions')
                    ->where('user_id', $user->id)
                    ->value('id');

                $activationCompletedBeforeCancellation =
                    ! $candidate->first_login
                    && ! $candidate->temporary_password
                    && $candidate->force_password_reset_at === null
                    && (int) $candidate->auth_generation === $beforeGeneration + 1
                    && Hash::check($newPassword, $candidate->password_hash);

                return false;
            }
        );

        try {
            $response = $this->postJson(
                '/api/platform/auth/activate',
                $payload
            );
        } finally {
            $armed = false;
        }

        $this->assertTrue(
            $boundaryReached,
            'The intended last-login persistence boundary was not reached.'
        );

        $this->assertNotEmpty(
            $sessionIdBeforeCancellation,
            'The session must exist before last-login persistence is cancelled.'
        );

        $this->assertTrue(
            $activationCompletedBeforeCancellation,
            'Activation must be completed before session issuance fails.'
        );

        $response->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Activation failed.')
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('session_id')
            ->assertJsonMissingPath('data.session_id');

        $this->assertSame(
            $initialTransactionLevel,
            DB::transactionLevel()
        );

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);

        $this->assertDatabaseMissing('authentication_sessions', [
            'id' => $sessionIdBeforeCancellation,
        ]);

        $user->refresh();

        $this->assertFalse($user->first_login);
        $this->assertFalse($user->temporary_password);
        $this->assertNull($user->temporary_password_expires_at);
        $this->assertNull($user->force_password_reset_at);
        $this->assertNotNull($user->password_changed_at);
        $this->assertNotNull($user->activated_at);
        $this->assertTrue($user->mfa_enabled);

        $this->assertSame(
            $beforeGeneration + 1,
            (int) $user->auth_generation
        );

        $this->assertSame(
            $beforeLastLogin,
            $user->getRawOriginal('last_login')
        );

        $this->assertSame(
            $beforeEmailVerifiedAt,
            $user->getRawOriginal('email_verified_at')
        );

        $this->assertNotSame(
            $beforePasswordHash,
            $user->password_hash
        );

        $this->assertTrue(
            Hash::check($newPassword, $user->password_hash)
        );

        $this->assertFalse(
            Hash::check('Correct#Platform99', $user->password_hash)
        );

        $this->assertTrue(
            DB::table('authentication_challenges')
                ->where('id', $payload['challenge_id'])
                ->where('user_id', $user->id)
                ->whereNotNull('consumed_at')
                ->exists()
        );

        $activatedState = $this->platformChallengeSecurityState($user);

        $this->postJson('/api/platform/auth/activate', $payload)
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Activation failed.')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.session_id');

        $this->assertSame(
            $activatedState,
            $this->platformChallengeSecurityState($user)
        );

        Mail::fake();

        $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Correct#Platform99',
        ])->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.session_id')
            ->assertJsonMissingPath('data.challenge_token');

        Mail::assertNothingSent();

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);

        $recoveryLogin = $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => $newPassword,
        ])->assertStatus(202)
            ->assertJsonPath('data.purpose', 'login')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.session_id');

        $this->assertNotEmpty(
            $recoveryLogin->json('data.challenge_id')
        );

        $this->assertNotSame(
            $payload['challenge_id'],
            $recoveryLogin->json('data.challenge_id')
        );

        Mail::assertSent(PlatformLoginOtpMail::class, 1);

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);

        $recovery = $this->postJson('/api/platform/auth/verify-otp', [
            'challenge_id' => $recoveryLogin->json('data.challenge_id'),
            'challenge_token' => $recoveryLogin->json('data.challenge_token'),
            'otp' => $this->sentOtp(),
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.authenticated', true)
            ->assertJsonPath('data.activation_required', false)
            ->assertJsonPath('data.user.scope', 'platform')
            ->assertJsonPath('data.user.school_id', null);

        $token = $recovery->json('data.token');
        $sessionId = $recovery->json('data.session_id');

        $this->assertIsString($token);
        $this->assertNotEmpty($token);
        $this->assertNotEmpty($sessionId);

        $this->assertNotSame(
            $sessionIdBeforeCancellation,
            $sessionId
        );

        $this->assertDatabaseHas('authentication_sessions', [
            'id' => $sessionId,
            'user_id' => $user->id,
            'school_id' => null,
            'revoked_at' => null,
        ]);

        $this->assertSame(
            1,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->count()
        );

        $this->assertTrue(
            DB::table('authentication_challenges')
                ->where('id', $recoveryLogin->json('data.challenge_id'))
                ->where('user_id', $user->id)
                ->whereNotNull('consumed_at')
                ->exists()
        );

        $user->refresh();

        $this->assertSame(
            $beforeGeneration + 1,
            (int) $user->auth_generation
        );

        $this->assertNotSame(
            $beforeLastLogin,
            $user->getRawOriginal('last_login')
        );

        $this->assertSame(
            $initialTransactionLevel,
            DB::transactionLevel()
        );

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk();
    }

    public function test_activation_rejects_temporary_password_reuse(): void
    {
        [, $login, $otp] = $this->beginLoginWithOtp();

        $verify = $this->postJson(
            '/api/platform/auth/verify-otp',
            [
                'challenge_id' => $login->json(
                    'data.challenge_id'
                ),

                'challenge_token' => $login->json(
                    'data.challenge_token'
                ),

                'otp' => $otp,
            ]
        );

        $this->postJson(
            '/api/platform/auth/activate',
            [
                'challenge_id' => $verify->json(
                    'data.challenge_id'
                ),

                'activation_token' => $verify->json(
                    'data.activation_token'
                ),

                'password' => 'Correct#Platform99',

                'password_confirmation' => 'Correct#Platform99',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonPath(
                'success',
                false
            );
    }

    public function test_activation_rejects_weak_new_password(): void
    {
        [, $login, $otp] = $this->beginLoginWithOtp();

        $verify = $this->postJson(
            '/api/platform/auth/verify-otp',
            [
                'challenge_id' => $login->json(
                    'data.challenge_id'
                ),

                'challenge_token' => $login->json(
                    'data.challenge_token'
                ),

                'otp' => $otp,
            ]
        );

        $this->postJson(
            '/api/platform/auth/activate',
            [
                'challenge_id' => $verify->json(
                    'data.challenge_id'
                ),

                'activation_token' => $verify->json(
                    'data.activation_token'
                ),

                'password' => 'weak',

                'password_confirmation' => 'weak',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonPath(
                'success',
                false
            );
    }

    public function test_activation_token_cannot_be_replayed(): void
    {
        [, $login, $otp] = $this->beginLoginWithOtp();

        $verify = $this->postJson(
            '/api/platform/auth/verify-otp',
            [
                'challenge_id' => $login->json(
                    'data.challenge_id'
                ),

                'challenge_token' => $login->json(
                    'data.challenge_token'
                ),

                'otp' => $otp,
            ]
        );

        $payload = [
            'challenge_id' => $verify->json(
                'data.challenge_id'
            ),

            'activation_token' => $verify->json(
                'data.activation_token'
            ),

            'password' => 'AnotherSecure#Password47',

            'password_confirmation' => 'AnotherSecure#Password47',
        ];

        $this->postJson(
            '/api/platform/auth/activate',
            $payload
        )->assertOk();

        $this->postJson(
            '/api/platform/auth/activate',
            $payload
        )
            ->assertUnauthorized()
            ->assertJsonPath(
                'message',
                'Activation failed.'
            );
    }

    public function test_returning_activated_platform_owner_receives_jwt_only_after_otp(): void
    {
        Mail::fake();

        $user = $this->platformUser();
        $headerCanary = 'auth009-platform-'.Str::random(32);
        $this->withHeader('User-Agent', $headerCanary);

        $user->forceFill([
            'first_login' => false,

            'temporary_password' => false,

            'temporary_password_expires_at' => null,

            'force_password_reset_at' => null,

            'email_verified_at' => now(),

            'activated_at' => now(),

            'mfa_enabled' => true,
        ])->save();

        $login = $this->postJson(
            '/api/platform/auth/login',
            [
                'identifier' => $user->email,

                'password' => 'Correct#Platform99',
            ]
        );

        $login
            ->assertStatus(202)
            ->assertJsonPath(
                'data.purpose',
                'login'
            )
            ->assertJsonMissingPath(
                'token'
            );

        $otp = $this->sentOtp();

        $this->postJson('/api/platform/auth/verify-otp', [
            'challenge_id' => $login->json('data.challenge_id'),
            'challenge_token' => $login->json('data.challenge_token'),
            'otp' => $otp === '000000' ? '111111' : '000000',
        ])->assertUnauthorized()->assertJsonMissingPath('data.token');

        $verify = $this->postJson(
            '/api/platform/auth/verify-otp',
            [
                'challenge_id' => $login->json(
                    'data.challenge_id'
                ),

                'challenge_token' => $login->json(
                    'data.challenge_token'
                ),

                'otp' => $otp,
            ]
        );

        $verify
            ->assertOk()
            ->assertJsonPath(
                'data.authenticated',
                true
            )
            ->assertJsonPath(
                'data.activation_required',
                false
            );

        $this->assertNotEmpty(
            $verify->json(
                'data.token'
            )
        );

        $events = DB::table('audit_logs')->where('module', 'Authentication')->where('user_id', $user->id)->get();
        $this->assertEqualsCanonicalizing([
            'platform_authentication_otp_challenge_created',
            'platform_authentication_otp_failed',
            'platform_authentication_login_succeeded',
        ], $events->pluck('action')->all());
        foreach ([$headerCanary, 'Correct#Platform99', $login->json('data.challenge_token'),
            $login->json('data.challenge_id'), $verify->json('data.token'), $verify->json('data.session_id')] as $secret) {
            $this->assertIsString($secret);
            $this->assertNotEmpty($secret);
            $this->assertStringNotContainsString($secret, $events->toJson());
        }
        foreach ($events as $event) {
            $this->assertNull($event->school_id);
            $this->assertNull($event->user_agent);
            $this->assertNull($event->old_values);
            $this->assertNull($event->new_values);
        }
    }

    public function test_unknown_platform_identifier_still_performs_password_verification(): void
    {
        Mail::fake();

        Hash::shouldReceive('check')
            ->once()
            ->withArgs(
                function (
                    string $password,
                    string $hash
                ): bool {
                    return $password === 'Incorrect#Platform99'
                        && $hash !== '';
                }
            )
            ->andReturn(false);

        $this->postJson(
            '/api/platform/auth/login',
            [
                'identifier' => 'missing-platform-owner@example.test',
                'password' => 'Incorrect#Platform99',
            ]
        )
            ->assertUnauthorized()
            ->assertJsonPath(
                'message',
                'Authentication failed.'
            );

        Mail::assertNothingSent();
    }

    public function test_school_user_cannot_use_platform_login(): void
    {
        Mail::fake();

        $schoolId = (string) Str::uuid();

        DB::table('schools')->insert([
            'id' => $schoolId,

            'school_name' => 'Tenant School',

            'school_code' => 'TENANT-1',

            'active' => true,

            'is_deleted' => false,

            'lifecycle_state' => 'active',

            'created_at' => now(),

            'updated_at' => now(),
        ]);

        User::create([
            'id' => (string) Str::uuid(),

            'school_id' => $schoolId,

            'role_id' => $this->schoolRoleId,

            'username' => 'school.admin',

            'password_hash' => Hash::make(
                'Correct#Platform99'
            ),

            'email' => 'school-admin@example.test',

            'first_name' => 'School',

            'last_name' => 'Admin',

            'active' => true,

            'first_login' => false,

            'auth_generation' => 1,

            'is_deleted' => false,
        ]);

        $this->postJson(
            '/api/platform/auth/login',
            [
                'identifier' => 'school-admin@example.test',

                'password' => 'Correct#Platform99',
            ]
        )
            ->assertUnauthorized()
            ->assertJsonPath(
                'message',
                'Authentication failed.'
            );

        Mail::assertNothingSent();
    }

    public function test_unknown_account_and_wrong_password_return_same_response(): void
    {
        Mail::fake();

        $user = $this->platformUser();

        $unknown = $this->postJson(
            '/api/platform/auth/login',
            [
                'identifier' => 'unknown@example.test',

                'password' => 'Wrong#Password99',
            ]
        );

        $wrong = $this->postJson(
            '/api/platform/auth/login',
            [
                'identifier' => $user->email,

                'password' => 'Wrong#Password99',
            ]
        );

        $unknown
            ->assertUnauthorized()
            ->assertExactJson([
                'success' => false,

                'message' => 'Authentication failed.',
            ]);

        $wrong
            ->assertUnauthorized()
            ->assertExactJson([
                'success' => false,

                'message' => 'Authentication failed.',
            ]);

        Mail::assertNothingSent();
    }

    public function test_expired_temporary_password_is_rejected(): void
    {
        Mail::fake();

        $user = $this->platformUser();

        $user->forceFill([
            'temporary_password_expires_at' => now()->subMinute(),
        ])->save();

        $this->postJson(
            '/api/platform/auth/login',
            [
                'identifier' => $user->email,

                'password' => 'Correct#Platform99',
            ]
        )
            ->assertUnauthorized()
            ->assertJsonPath(
                'message',
                'Authentication failed.'
            );

        Mail::assertNothingSent();
    }

    public function test_platform_login_response_never_contains_otp_plaintext(): void
    {
        Mail::fake();

        $user = $this->platformUser();

        $response = $this->postJson(
            '/api/platform/auth/login',
            [
                'identifier' => $user->username,

                'password' => 'Correct#Platform99',
            ]
        );

        $response->assertStatus(202);

        $payload = json_encode(
            $response->json(),
            JSON_THROW_ON_ERROR
        );

        Mail::assertSent(
            PlatformLoginOtpMail::class,
            function (
                PlatformLoginOtpMail $mail
            ) use ($payload) {
                $this->assertStringNotContainsString(
                    $mail->otp,
                    $payload
                );

                return true;
            }
        );
    }

    public function test_platform_password_lockout_lifecycle(): void
    {
        $this->withoutMiddleware(
            ThrottleRequests::class
        );

        Mail::fake();

        $this->freezeSecond();

        $user = $this->platformUser();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/platform/auth/login', [
                'identifier' => $user->email,
                'password' => 'Wrong#Password99',
            ])->assertUnauthorized()
                ->assertExactJson([
                    'success' => false,
                    'message' => 'Authentication failed.',
                ]);

            $user->refresh();

            $this->assertSame(
                $attempt,
                (int) $user->failed_login_attempts
            );

            if ($attempt < 5) {
                $this->assertNull($user->account_locked_until);
            }
        }

        $this->assertNotNull($user->account_locked_until);

        $this->assertTrue(
            $user->account_locked_until->equalTo(now()->addMinutes(15))
        );

        $lockedUntil = $user->account_locked_until->copy();

        $this->travel(5)->minutes();

        $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Correct#Platform99',
        ])->assertUnauthorized();

        $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Wrong#Password99',
        ])->assertUnauthorized();

        Mail::assertNothingSent();

        $user->refresh();

        $this->assertSame(5, (int) $user->failed_login_attempts);

        $this->assertTrue(
            $user->account_locked_until->equalTo($lockedUntil)
        );

        $this->travel(11)->minutes();

        $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Correct#Platform99',
        ])->assertStatus(202)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        $user->refresh();

        $this->assertSame(0, (int) $user->failed_login_attempts);
        $this->assertNull($user->account_locked_until);

        Mail::assertSent(PlatformLoginOtpMail::class);
    }

    public function test_platform_password_failure_after_expired_lock_starts_fresh_allowance(): void
    {
        Mail::fake();

        $user = $this->platformUser();

        $user->forceFill([
            'failed_login_attempts' => 5,
            'last_failed_login' => now()->subMinutes(16),
            'account_locked_until' => now()->subMinute(),
        ])->save();

        $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Wrong#Password99',
        ])->assertUnauthorized();

        $user->refresh();

        $this->assertSame(1, (int) $user->failed_login_attempts);
        $this->assertNull($user->account_locked_until);

        Mail::assertNothingSent();
    }

    private function beginLogin(): array
    {
        Mail::fake();

        $user = $this->platformUser();

        $response = $this->postJson(
            '/api/platform/auth/login',
            [
                'identifier' => $user->email,

                'password' => 'Correct#Platform99',
            ]
        );

        return [
            $user,
            $response,
        ];
    }

    private function beginLoginWithOtp(): array
    {
        [$user, $response] = $this->beginLogin();

        $response->assertStatus(202);

        return [
            $user,
            $response,
            $this->sentOtp(),
        ];
    }

    private function sentOtp(): string
    {
        $otp = null;

        Mail::assertSent(
            PlatformLoginOtpMail::class,
            function (
                PlatformLoginOtpMail $mail
            ) use (&$otp) {
                $otp = $mail->otp;

                return true;
            }
        );

        if (! $otp) {
            throw new RuntimeException(
                'Expected OTP mail was not sent.'
            );
        }

        return $otp;
    }

    public function test_stale_platform_challenge_rejects_changed_generation(): void
    {
        $this->assertStalePlatformOtpRejected('generation');
    }

    public function test_stale_platform_challenge_rejects_changed_password(): void
    {
        $this->assertStalePlatformOtpRejected('password');
    }

    public function test_stale_platform_challenge_rejects_changed_email(): void
    {
        $this->assertStalePlatformOtpRejected('email');
    }

    public function test_stale_platform_challenge_rejects_expired_temporary_password(): void
    {
        $this->assertStalePlatformOtpRejected('expiry');
    }

    public function test_stale_platform_activation_rejects_changed_generation(): void
    {
        $this->assertStalePlatformActivationRejected('generation');
    }

    public function test_stale_platform_activation_rejects_expired_temporary_password(): void
    {
        $this->assertStalePlatformActivationRejected('expiry');
    }

    private function assertStalePlatformOtpRejected(string $mutation): void
    {
        [$user, $login, $otp] = $this->beginLoginWithOtp();

        $login->assertStatus(202);

        $this->mutatePlatformChallengeCredential($user, $mutation);

        $before = $this->platformChallengeSecurityState($user);

        $response = $this->postJson(
            '/api/platform/auth/verify-otp',
            [
                'challenge_id' => $login->json('data.challenge_id'),
                'challenge_token' => $login->json('data.challenge_token'),
                'otp' => $otp,
            ]
        );

        $response
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Verification failed.')
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.activation_token');

        $this->assertSame(
            $before,
            $this->platformChallengeSecurityState($user)
        );

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);
    }

    private function assertStalePlatformActivationRejected(string $mutation): void
    {
        [$user, $login, $otp] = $this->beginLoginWithOtp();

        $verify = $this->postJson(
            '/api/platform/auth/verify-otp',
            [
                'challenge_id' => $login->json('data.challenge_id'),
                'challenge_token' => $login->json('data.challenge_token'),
                'otp' => $otp,
            ]
        )->assertStatus(202);

        $this->assertNotEmpty(
            $verify->json('data.activation_token')
        );

        $this->mutatePlatformChallengeCredential($user, $mutation);

        $before = $this->platformChallengeSecurityState($user);

        $password = 'NewSecure#Platform84';

        $response = $this->postJson(
            '/api/platform/auth/activate',
            [
                'challenge_id' => $verify->json('data.challenge_id'),
                'activation_token' => $verify->json('data.activation_token'),
                'password' => $password,
                'password_confirmation' => $password,
            ]
        );

        $response
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Activation failed.')
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        $this->assertSame(
            $before,
            $this->platformChallengeSecurityState($user)
        );

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);
    }

    private function mutatePlatformChallengeCredential(
        User $user,
        string $mutation
    ): void {
        $user->refresh();

        $changes = match ($mutation) {
            'generation' => [
                'auth_generation' => (int) $user->auth_generation + 1,
            ],
            'password' => [
                'password_hash' => Hash::make('Rotated#Platform99'),
            ],
            'email' => [
                'email' => 'rotated-'.Str::random(12).'@example.test',
            ],
            'expiry' => [
                'temporary_password_expires_at' => now()->subMinute(),
            ],
            default => throw new RuntimeException('Unknown credential mutation.'),
        };

        $this->assertSame(
            1,
            DB::table('users')
                ->where('id', $user->id)
                ->update($changes)
        );
    }

    private function platformChallengeSecurityState(User $user): array
    {
        $state = DB::table('users')
            ->where('id', $user->id)
            ->first([
                'password_hash',
                'auth_generation',
                'email',
                'email_verified_at',
                'first_login',
                'temporary_password',
                'temporary_password_expires_at',
                'force_password_reset_at',
                'activated_at',
                'failed_login_attempts',
                'account_locked_until',
                'last_failed_login',
                'last_login',
            ]);

        $this->assertNotNull($state);

        return (array) $state;
    }

    public function test_platform_session_race_rejects_generation_change_after_otp(): void
    {
        $this->assertPlatformSessionRaceRejected('otp', 'generation');
    }

    public function test_platform_session_race_rejects_password_change_after_otp(): void
    {
        $this->assertPlatformSessionRaceRejected('otp', 'password');
    }

    public function test_platform_session_race_rejects_generation_change_after_activation(): void
    {
        $this->assertPlatformSessionRaceRejected('activation', 'generation');
    }

    public function test_platform_session_race_rejects_password_change_after_activation(): void
    {
        $this->assertPlatformSessionRaceRejected('activation', 'password');
    }

    private function assertPlatformSessionRaceRejected(
        string $stage,
        string $mutation
    ): void {
        Mail::fake();

        $user = $this->platformUser();

        if ($stage === 'otp') {
            $user->forceFill([
                'first_login' => false,
                'temporary_password' => false,
                'temporary_password_expires_at' => null,
                'force_password_reset_at' => null,
                'email_verified_at' => now(),
                'activated_at' => now(),
                'mfa_enabled' => true,
            ])->save();
        }

        $login = $this->postJson(
            '/api/platform/auth/login',
            [
                'identifier' => $user->email,
                'password' => 'Correct#Platform99',
            ]
        )->assertStatus(202);

        $challengeId = $login->json('data.challenge_id');

        $this->assertNotEmpty($challengeId);

        $otpPayload = [
            'challenge_id' => $challengeId,
            'challenge_token' => $login->json('data.challenge_token'),
            'otp' => $this->sentOtp(),
        ];

        $endpoint = '/api/platform/auth/verify-otp';
        $payload = $otpPayload;
        $expectedMessage = 'Verification failed.';

        if ($stage === 'activation') {
            $verify = $this->postJson(
                $endpoint,
                $otpPayload
            )->assertStatus(202);

            $this->assertNotEmpty(
                $verify->json('data.activation_token')
            );

            $challengeId = $verify->json('data.challenge_id');

            $endpoint = '/api/platform/auth/activate';

            $payload = [
                'challenge_id' => $challengeId,
                'activation_token' => $verify->json('data.activation_token'),
                'password' => 'NewSecure#Platform84',
                'password_confirmation' => 'NewSecure#Platform84',
            ];

            $expectedMessage = 'Activation failed.';
        }

        $this->assertDatabaseHas('authentication_challenges', [
            'id' => $challengeId,
            'user_id' => $user->id,
            'consumed_at' => null,
        ]);

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);

        $initialTransactionLevel = DB::transactionLevel();

        $boundaryReached = false;
        $expectedState = null;

        Event::listen(
            TransactionCommitted::class,
            function (
                TransactionCommitted $event
            ) use (
                $user,
                $challengeId,
                $mutation,
                $initialTransactionLevel,
                &$boundaryReached,
                &$expectedState
            ): void {
                if (
                    $boundaryReached
                    || $event->connection !== DB::connection()
                    || $event->connection->transactionLevel() !== $initialTransactionLevel
                ) {
                    return;
                }

                $consumed = DB::table('authentication_challenges')
                    ->where('id', $challengeId)
                    ->where('user_id', $user->id)
                    ->whereNotNull('consumed_at')
                    ->exists();

                if (! $consumed) {
                    return;
                }

                $boundaryReached = true;

                $this->assertDatabaseMissing('authentication_sessions', [
                    'user_id' => $user->id,
                ]);

                $this->mutatePlatformChallengeCredential(
                    $user,
                    $mutation
                );

                $expectedState = $this->platformChallengeSecurityState(
                    $user
                );
            }
        );

        $response = $this->postJson(
            $endpoint,
            $payload
        );

        $this->assertTrue(
            $boundaryReached,
            'The post-transaction credential mutation boundary was not reached.'
        );

        $this->assertNotNull($expectedState);

        $response
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', $expectedMessage)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.session_id');

        $this->assertSame(
            $expectedState,
            $this->platformChallengeSecurityState($user)
        );

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);

        $this->assertDatabaseHas('authentication_challenges', [
            'id' => $challengeId,
            'user_id' => $user->id,
        ]);

        $this->assertTrue(
            DB::table('authentication_challenges')
                ->where('id', $challengeId)
                ->whereNotNull('consumed_at')
                ->exists()
        );
    }

    public function test_platform_jwt_lifecycle_accepts_genuine_otp_session(): void
    {
        [$user, $token, $sessionId] = $this->authenticatedPlatformSession();

        $claims = $this->platformJwtClaims($token);

        $this->assertArrayHasKey('school_id', $claims);
        $this->assertNull($claims['school_id']);
        $this->assertSame($user->id, $claims['sub']);
        $this->assertSame($user->auth_generation, $claims['auth_generation']);

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.scope', 'platform')
            ->assertJsonPath('user.school_id', null);

        $this->assertDatabaseHas('authentication_sessions', [
            'id' => $sessionId,
            'user_id' => $user->id,
            'school_id' => null,
            'revoked_at' => null,
        ]);
    }

    public function test_platform_jwt_lifecycle_refresh_rotates_token(): void
    {
        [$user, $token] = $this->authenticatedPlatformSession();

        $response = $this->withToken($token)
            ->postJson('/api/auth/refresh')
            ->assertOk()
            ->assertJsonPath('success', true);

        $newToken = $response->json('data.token');

        $this->assertIsString($newToken);
        $this->assertNotSame($token, $newToken);

        $oldClaims = $this->platformJwtClaims($token);
        $newClaims = $this->platformJwtClaims($newToken);

        $this->assertArrayHasKey('school_id', $newClaims);
        $this->assertNull($newClaims['school_id']);
        $this->assertSame($user->id, $newClaims['sub']);
        $this->assertSame($oldClaims['auth_generation'], $newClaims['auth_generation']);
        $this->assertNotSame($oldClaims['jti'], $newClaims['jti']);

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->withToken($newToken)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.scope', 'platform');
    }

    public function test_platform_jwt_lifecycle_revoked_session_cannot_access_me(): void
    {
        [$user, $token, $sessionId] = $this->authenticatedPlatformSession();

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk();

        $this->revokePlatformTestSession($sessionId);

        $before = $this->platformChallengeSecurityState($user);

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertJsonMissingPath('user')
            ->assertJsonMissingPath('data.user');

        $this->assertSame(
            $before,
            $this->platformChallengeSecurityState($user)
        );
    }

    public function test_platform_jwt_lifecycle_revoked_session_cannot_refresh(): void
    {
        [$user, $token, $sessionId] = $this->authenticatedPlatformSession();

        $this->revokePlatformTestSession($sessionId);

        $before = $this->platformChallengeSecurityState($user);

        $this->withToken($token)
            ->postJson('/api/auth/refresh')
            ->assertUnauthorized()
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        $this->assertSame(
            $before,
            $this->platformChallengeSecurityState($user)
        );
    }

    public function test_platform_jwt_lifecycle_refresh_updates_tracked_session(): void
    {
        [$user, $token, $sessionId] = $this->authenticatedPlatformSession();

        $before = DB::table('authentication_sessions')
            ->where('id', $sessionId)
            ->first();

        $this->assertNotNull($before);
        $this->assertNotEmpty($before->token_jti_hash);

        $response = $this->withToken($token)
            ->postJson('/api/auth/refresh')
            ->assertOk();

        $newToken = $response->json('data.token');

        $this->assertIsString($newToken);
        $this->assertNotSame($token, $newToken);

        $after = DB::table('authentication_sessions')
            ->where('id', $sessionId)
            ->first();

        $this->assertNotNull($after);
        $this->assertSame($user->id, $after->user_id);
        $this->assertNull($after->school_id);
        $this->assertNull($after->revoked_at);
        $this->assertNotEmpty($after->token_jti_hash);
        $this->assertNotSame(
            $before->token_jti_hash,
            $after->token_jti_hash
        );

        $this->assertSame(
            1,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->whereNull('revoked_at')
                ->count()
        );

        $this->withToken($newToken)
            ->getJson('/api/auth/me')
            ->assertOk();
    }

    public function test_platform_jwt_lifecycle_logout_invalidates_token(): void
    {
        [, $token] = $this->authenticatedPlatformSession();

        $this->withToken($token)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->withToken($token)
            ->postJson('/api/auth/refresh')
            ->assertUnauthorized()
            ->assertJsonMissingPath('data.token');
    }

    public function test_platform_jwt_lifecycle_logout_revokes_tracked_session(): void
    {
        [, $token, $sessionId] = $this->authenticatedPlatformSession();

        $this->withToken($token)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $session = DB::table('authentication_sessions')
            ->where('id', $sessionId)
            ->first();

        $this->assertNotNull($session);
        $this->assertNotNull($session->revoked_at);
        $this->assertNotEmpty($session->revocation_reason);
    }

    public function test_platform_jwt_lifecycle_forced_reset_blocks_existing_token(): void
    {
        [$user, $token] = $this->authenticatedPlatformSession();

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk();

        $this->assertSame(
            1,
            DB::table('users')
                ->where('id', $user->id)
                ->update([
                    'force_password_reset_at' => now(),
                ])
        );

        $before = $this->platformChallengeSecurityState($user);

        $response = $this->withToken($token)
            ->getJson('/api/auth/me');

        $this->assertContains($response->status(), [401, 403]);

        $response->assertJsonMissingPath('user')
            ->assertJsonMissingPath('data.user');

        $this->withToken($token)
            ->postJson('/api/auth/refresh')
            ->assertUnauthorized()
            ->assertJsonMissingPath('data.token');

        $this->assertSame(
            $before,
            $this->platformChallengeSecurityState($user)
        );
    }

    public function test_platform_first_login_blocks_existing_jwt(): void
    {
        $this->assertRestrictedPlatformJwt([
            'first_login' => true,
        ]);
    }

    public function test_platform_temporary_password_blocks_existing_jwt(): void
    {
        $this->assertRestrictedPlatformJwt([
            'temporary_password' => true,
            'temporary_password_expires_at' => now()->addHour(),
        ]);
    }

    public function test_platform_expired_temporary_password_blocks_existing_jwt(): void
    {
        $this->assertRestrictedPlatformJwt([
            'temporary_password' => true,
            'temporary_password_expires_at' => now()->subMinute(),
        ]);
    }

    public function test_restricted_platform_account_can_logout(): void
    {
        [$user, $token, $sessionId] = $this->authenticatedPlatformSession();

        DB::table('users')->where('id', $user->id)->update([
            'force_password_reset_at' => now(),
        ]);

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->withToken($token)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $session = DB::table('authentication_sessions')
            ->where('id', $sessionId)
            ->first();

        $this->assertNotNull($session);
        $this->assertNotNull($session->revoked_at);
        $this->assertNotEmpty($session->revocation_reason);

        DB::table('users')->where('id', $user->id)->update([
            'force_password_reset_at' => null,
        ]);

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->withToken($token)
            ->postJson('/api/auth/refresh')
            ->assertUnauthorized();
    }

    public function test_revoked_platform_session_cannot_use_logout_exception(): void
    {
        [$user, $token, $sessionId] = $this->authenticatedPlatformSession();

        DB::table('users')->where('id', $user->id)->update([
            'force_password_reset_at' => now(),
        ]);

        $this->revokePlatformTestSession($sessionId);

        $before = DB::table('authentication_sessions')
            ->where('id', $sessionId)
            ->first();

        $this->withToken($token)
            ->postJson('/api/auth/logout')
            ->assertUnauthorized();

        $this->assertEquals(
            $before,
            DB::table('authentication_sessions')
                ->where('id', $sessionId)
                ->first()
        );
    }

    public function test_platform_jwt_without_tracked_session_is_rejected(): void
    {
        [, $token, $sessionId] = $this->authenticatedPlatformSession();

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk();

        $this->assertSame(
            1,
            DB::table('authentication_sessions')
                ->where('id', $sessionId)
                ->delete()
        );

        $this->assertPlatformSessionRejected($token);
    }

    public function test_platform_jwt_with_ambiguous_sessions_is_rejected(): void
    {
        [, $token, $sessionId] = $this->authenticatedPlatformSession();

        $original = DB::table('authentication_sessions')
            ->where('id', $sessionId)
            ->first();

        $this->assertNotNull($original);
        $this->assertNotEmpty($original->token_jti_hash);

        $duplicate = (array) $original;
        $duplicate['id'] = (string) Str::uuid();

        SchoolBusinessTestDatabase::assertIsolated();
        $level = DB::transactionLevel();
        $this->assertGreaterThan(0, $level);
        DB::beginTransaction();
        try {
            DB::statement('DROP INDEX auth_sessions_platform_jti_unique');
            DB::table('authentication_sessions')->insert($duplicate);

            $this->assertPlatformSessionRejected($token);
        } finally {
            DB::rollBack($level);
        }
        $this->assertSame($level, DB::transactionLevel());
        $this->assertDatabaseMissing('authentication_sessions', ['id' => $duplicate['id']]);
        $this->assertNotNull(DB::selectOne("SELECT 1 FROM pg_index WHERE indexrelid = to_regclass('auth_sessions_platform_jti_unique') AND indisunique AND indisvalid AND indisready"));
    }

    public function test_revoking_one_platform_session_preserves_another(): void
    {
        [$user, $tokenA, $sessionA] = $this->authenticatedPlatformSession();
        [, $tokenB, $sessionB] = $this->authenticatedPlatformSession($user);

        $this->assertNotSame($sessionA, $sessionB);
        $this->assertNotSame($tokenA, $tokenB);

        $this->withToken($tokenA)->getJson('/api/auth/me')->assertOk();
        $this->withToken($tokenB)->getJson('/api/auth/me')->assertOk();

        $beforeB = DB::table('authentication_sessions')
            ->where('id', $sessionB)
            ->first();

        $this->revokePlatformTestSession($sessionA);

        $this->assertPlatformSessionRejected($tokenA);

        $this->withToken($tokenB)->getJson('/api/auth/me')->assertOk();

        $this->assertEquals(
            $beforeB,
            DB::table('authentication_sessions')
                ->where('id', $sessionB)
                ->first()
        );
    }

    public function test_refreshing_one_platform_session_preserves_another(): void
    {
        [$user, $tokenA, $sessionA] = $this->authenticatedPlatformSession();
        [, $tokenB, $sessionB] = $this->authenticatedPlatformSession($user);

        $this->assertNotSame($sessionA, $sessionB);
        $this->assertNotSame($tokenA, $tokenB);

        $this->withToken($tokenA)->getJson('/api/auth/me')->assertOk();
        $this->withToken($tokenB)->getJson('/api/auth/me')->assertOk();

        $beforeB = DB::table('authentication_sessions')
            ->where('id', $sessionB)
            ->first();

        $newToken = $this->withToken($tokenA)
            ->postJson('/api/auth/refresh')
            ->assertOk()
            ->json('data.token');

        $this->assertIsString($newToken);
        $this->assertNotSame($tokenA, $newToken);

        $this->assertPlatformSessionRejected($tokenA);

        $this->withToken($newToken)->getJson('/api/auth/me')->assertOk();
        $this->withToken($tokenB)->getJson('/api/auth/me')->assertOk();

        $this->assertEquals(
            $beforeB,
            DB::table('authentication_sessions')
                ->where('id', $sessionB)
                ->first()
        );

        $this->assertSame(
            2,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->whereNull('revoked_at')
                ->count()
        );
    }

    private function assertRestrictedPlatformJwt(array $changes): void
    {
        [$user, $token, $sessionId] = $this->authenticatedPlatformSession();

        $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $this->assertSame(
            1,
            DB::table('users')->where('id', $user->id)->update($changes)
        );

        $before = $this->platformChallengeSecurityState($user);

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertJsonMissingPath('user')
            ->assertJsonMissingPath('data.user');

        $this->withToken($token)
            ->postJson('/api/auth/refresh')
            ->assertUnauthorized()
            ->assertJsonMissingPath('data.token');

        $this->assertSame(
            $before,
            $this->platformChallengeSecurityState($user)
        );

        $this->assertDatabaseHas('authentication_sessions', [
            'id' => $sessionId,
            'revoked_at' => null,
        ]);
    }

    private function assertPlatformSessionRejected(string $token): void
    {
        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertJsonMissingPath('data.user');

        $this->withToken($token)
            ->postJson('/api/auth/refresh')
            ->assertUnauthorized()
            ->assertJsonMissingPath('data.token');

        $this->withToken($token)
            ->postJson('/api/auth/logout')
            ->assertUnauthorized();
    }

    public function test_platform_issuance_rejects_cancelled_session_creation(): void
    {
        $this->assertPlatformIssuancePersistenceFailure('session');
    }

    public function test_platform_issuance_rolls_back_session_when_last_login_update_is_cancelled(): void
    {
        $this->assertPlatformIssuancePersistenceFailure('last_login');
    }

    public function test_platform_fresh_login_recovers_after_failed_session_issuance(): void
    {
        $this->assertPlatformIssuancePersistenceFailure('session', true);
    }

    private function assertPlatformIssuancePersistenceFailure(
        string $boundary,
        bool $recover = false
    ): void {
        Mail::fake();

        $user = $this->platformUser();

        $user->forceFill([
            'first_login' => false,
            'temporary_password' => false,
            'temporary_password_expires_at' => null,
            'force_password_reset_at' => null,
            'email_verified_at' => now(),
            'activated_at' => now(),
            'mfa_enabled' => true,
            'last_login' => now()->subDay(),
        ])->save();

        $login = $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Correct#Platform99',
        ])->assertStatus(202)
            ->assertJsonMissingPath('data.token');

        $payload = [
            'challenge_id' => $login->json('data.challenge_id'),
            'challenge_token' => $login->json('data.challenge_token'),
            'otp' => $this->sentOtp(),
        ];

        $before = $this->platformChallengeSecurityState($user);

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);

        $initialTransactionLevel = DB::transactionLevel();

        $armed = true;
        $boundaryReached = false;
        $sessionExistedBeforeCancellation = false;

        if ($boundary === 'session') {
            Event::listen(
                'eloquent.creating: '.AuthenticationSession::class,
                function ($session) use (
                    $user,
                    &$armed,
                    &$boundaryReached
                ) {
                    if (! $armed || $session->user_id !== $user->id) {
                        return null;
                    }

                    $boundaryReached = true;

                    return false;
                }
            );
        } elseif ($boundary === 'last_login') {
            Event::listen(
                'eloquent.updating: '.User::class,
                function (User $candidate) use (
                    $user,
                    &$armed,
                    &$boundaryReached,
                    &$sessionExistedBeforeCancellation
                ) {
                    if (
                        ! $armed
                        || $candidate->id !== $user->id
                        || ! $candidate->isDirty('last_login')
                    ) {
                        return null;
                    }

                    $boundaryReached = true;

                    $sessionExistedBeforeCancellation = DB::table('authentication_sessions')
                        ->where('user_id', $user->id)
                        ->exists();

                    return false;
                }
            );
        } else {
            throw new RuntimeException('Unknown persistence failure boundary.');
        }

        try {
            $response = $this->postJson(
                '/api/platform/auth/verify-otp',
                $payload
            );
        } finally {
            $armed = false;
        }

        $this->assertTrue(
            $boundaryReached,
            'The intended persistence failure boundary was not reached.'
        );

        if ($boundary === 'last_login') {
            $this->assertTrue(
                $sessionExistedBeforeCancellation,
                'The session must exist before the last-login write is cancelled.'
            );
        }

        $response->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Verification failed.')
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.session_id');

        $this->assertSame(
            $before,
            $this->platformChallengeSecurityState($user)
        );

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);

        $this->assertSame(
            $initialTransactionLevel,
            DB::transactionLevel()
        );

        $this->assertTrue(
            DB::table('authentication_challenges')
                ->where('id', $payload['challenge_id'])
                ->where('user_id', $user->id)
                ->whereNotNull('consumed_at')
                ->exists()
        );

        $this->postJson('/api/platform/auth/verify-otp', $payload)
            ->assertUnauthorized()
            ->assertJsonMissingPath('data.token');

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);

        if ($recover) {
            [$recoveredUser, $token, $sessionId] =
                $this->authenticatedPlatformSession($user->fresh());

            $this->assertSame($user->id, $recoveredUser->id);

            $this->assertDatabaseHas('authentication_sessions', [
                'id' => $sessionId,
                'user_id' => $user->id,
                'revoked_at' => null,
            ]);

            $this->assertSame(
                1,
                DB::table('authentication_sessions')
                    ->where('user_id', $user->id)
                    ->count()
            );

            $this->withToken($token)
                ->getJson('/api/auth/me')
                ->assertOk();
        }
    }

    public function test_platform_issuance_rejects_missing_jti(): void
    {
        $this->assertMalformedPlatformIssuanceRejected('missing_jti');
    }

    public function test_platform_issuance_rejects_empty_jti(): void
    {
        $this->assertMalformedPlatformIssuanceRejected('empty_jti');
    }

    public function test_platform_issuance_rejects_boolean_jti(): void
    {
        $this->assertMalformedPlatformIssuanceRejected('boolean_jti');
    }

    public function test_platform_issuance_rejects_invalid_signature(): void
    {
        $this->assertMalformedPlatformIssuanceRejected('signature');
    }

    public function test_platform_issuance_rejects_incorrect_subject(): void
    {
        $this->assertMalformedPlatformIssuanceRejected('subject');
    }

    public function test_platform_issuance_rejects_incorrect_school(): void
    {
        $this->assertMalformedPlatformIssuanceRejected('school');
    }

    public function test_platform_issuance_rejects_incorrect_generation(): void
    {
        $this->assertMalformedPlatformIssuanceRejected('generation');
    }

    private function assertMalformedPlatformIssuanceRejected(
        string $defect
    ): void {
        $this->assertTrue(app()->environment('testing'));

        SchoolBusinessTestDatabase::assertIsolated();

        $this->assertSame('HS256', config('jwt.algo'));

        Mail::fake();

        $user = $this->platformUser();

        $user->forceFill([
            'first_login' => false,
            'temporary_password' => false,
            'temporary_password_expires_at' => null,
            'force_password_reset_at' => null,
            'email_verified_at' => now(),
            'activated_at' => now(),
            'mfa_enabled' => true,
            'last_login' => now()->subDay(),
        ])->save();

        $login = $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Correct#Platform99',
        ])->assertStatus(202)
            ->assertJsonMissingPath('data.token');

        $payload = [
            'challenge_id' => $login->json('data.challenge_id'),
            'challenge_token' => $login->json('data.challenge_token'),
            'otp' => $this->sentOtp(),
        ];

        $before = $this->platformChallengeSecurityState($user);

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);

        $initialTransactionLevel = DB::transactionLevel();

        $manager = JWTAuth::manager();

        $genuine = $manager->getJWTProvider();

        $property = new \ReflectionProperty($manager, 'provider');

        $secret = config('jwt.secret');

        $this->assertIsString($secret);
        $this->assertGreaterThanOrEqual(32, strlen($secret));

        $calls = 0;
        $injectedClaims = null;
        $injectedToken = null;
        $originalClaims = null;

        $interceptor = \Mockery::mock(
            JWT::class
        );

        $interceptor->shouldReceive('encode')
            ->andReturnUsing(function (array $claims) use (
                $genuine,
                $defect,
                $secret,
                &$calls,
                &$injectedClaims,
                &$injectedToken,
                &$originalClaims
            ): string {
                $calls++;

                $validToken = $genuine->encode($claims);

                $verified = $genuine->decode($validToken);

                $this->assertIsArray($verified);

                $originalClaims = $this->platformJwtClaims($validToken);

                $modified = $originalClaims;

                switch ($defect) {
                    case 'missing_jti':
                        unset($modified['jti']);
                        break;

                    case 'empty_jti':
                        $modified['jti'] = '';
                        break;

                    case 'boolean_jti':
                        $modified['jti'] = true;
                        break;

                    case 'signature':
                        break;

                    case 'subject':
                        $modified['sub'] = (string) Str::uuid();
                        break;

                    case 'school':
                        $modified['school_id'] = (string) Str::uuid();
                        break;

                    case 'generation':
                        $modified['auth_generation'] =
                            $originalClaims['auth_generation'] + 1;
                        break;

                    default:
                        throw new RuntimeException('Unknown issuance defect.');
                }

                $encode = static fn (string $value): string => rtrim(
                    strtr(base64_encode($value), '+/', '-_'),
                    '='
                );

                $segments = explode('.', $validToken);

                $message = $segments[0].'.'.$encode(json_encode(
                    $modified,
                    JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
                ));

                $signature = hash_hmac(
                    'sha256',
                    $message,
                    $secret,
                    true
                );

                if ($defect === 'signature') {
                    $signature[0] = chr(ord($signature[0]) ^ 1);
                }

                $injectedToken = $message.'.'.$encode($signature);

                $injectedClaims = $this->platformJwtClaims($injectedToken);

                return $injectedToken;
            });

        $interceptor->shouldReceive('decode')
            ->andReturnUsing(
                static fn ($token) => $genuine->decode($token)
            );

        $property->setValue($manager, $interceptor);

        try {
            $response = $this->postJson(
                '/api/platform/auth/verify-otp',
                $payload
            );
        } finally {
            $property->setValue($manager, $genuine);
        }

        $this->assertSame($genuine, $manager->getJWTProvider());

        $this->assertSame(
            1,
            $calls,
            'The intended token issuance boundary was not reached exactly once.'
        );

        $this->assertIsString($injectedToken);
        $this->assertIsArray($injectedClaims);
        $this->assertIsArray($originalClaims);

        $this->assertSame((string) $user->id, $originalClaims['sub']);
        $this->assertNull($originalClaims['school_id']);
        $this->assertSame(
            $user->fresh()->auth_generation,
            $originalClaims['auth_generation']
        );

        $this->assertIsString($originalClaims['jti']);
        $this->assertNotEmpty($originalClaims['jti']);

        $expectedClaims = $originalClaims;

        switch ($defect) {
            case 'missing_jti':
                unset($expectedClaims['jti']);
                $this->assertArrayNotHasKey('jti', $injectedClaims);
                break;

            case 'empty_jti':
                $expectedClaims['jti'] = '';
                break;

            case 'boolean_jti':
                $expectedClaims['jti'] = true;
                break;

            case 'signature':
                break;

            case 'subject':
                $this->assertNotSame(
                    $originalClaims['sub'],
                    $injectedClaims['sub']
                );
                $expectedClaims['sub'] = $injectedClaims['sub'];
                break;

            case 'school':
                $this->assertIsString($injectedClaims['school_id']);
                $expectedClaims['school_id'] = $injectedClaims['school_id'];
                break;

            case 'generation':
                $expectedClaims['auth_generation']++;
                break;
        }

        $this->assertSame($expectedClaims, $injectedClaims);

        $segments = explode('.', $injectedToken);

        $encodedSignature = strtr($segments[2], '-_', '+/');

        $encodedSignature .= str_repeat(
            '=',
            (4 - strlen($encodedSignature) % 4) % 4
        );

        $actualSignature = base64_decode($encodedSignature, true);

        $this->assertIsString($actualSignature);

        $expectedSignature = hash_hmac(
            'sha256',
            $segments[0].'.'.$segments[1],
            $secret,
            true
        );

        $this->assertSame(
            $defect !== 'signature',
            hash_equals($expectedSignature, $actualSignature)
        );

        $response->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Verification failed.')
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.session_id');

        $this->assertSame(
            $before,
            $this->platformChallengeSecurityState($user)
        );

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);

        $this->assertSame(
            $initialTransactionLevel,
            DB::transactionLevel()
        );

        $this->assertTrue(
            DB::table('authentication_challenges')
                ->where('id', $payload['challenge_id'])
                ->where('user_id', $user->id)
                ->whereNotNull('consumed_at')
                ->exists()
        );

        $this->postJson('/api/platform/auth/verify-otp', $payload)
            ->assertUnauthorized()
            ->assertJsonMissingPath('data.token');

        $this->assertDatabaseMissing('authentication_sessions', [
            'user_id' => $user->id,
        ]);
    }

    private function authenticatedPlatformSession(?User $existingUser = null): array
    {
        Mail::fake();

        $user = $existingUser ?? $this->platformUser();

        $user->forceFill([
            'first_login' => false,
            'temporary_password' => false,
            'temporary_password_expires_at' => null,
            'force_password_reset_at' => null,
            'email_verified_at' => now(),
            'activated_at' => now(),
            'mfa_enabled' => true,
        ])->save();

        $login = $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => 'Correct#Platform99',
        ])->assertStatus(202)
            ->assertJsonMissingPath('data.token');

        $response = $this->postJson('/api/platform/auth/verify-otp', [
            'challenge_id' => $login->json('data.challenge_id'),
            'challenge_token' => $login->json('data.challenge_token'),
            'otp' => $this->sentOtp(),
        ])->assertOk()
            ->assertJsonPath('data.authenticated', true);

        $token = $response->json('data.token');
        $sessionId = $response->json('data.session_id');

        $this->assertIsString($token);
        $this->assertNotEmpty($token);
        $this->assertIsString($sessionId);
        $this->assertTrue(Str::isUuid($sessionId));

        $this->assertDatabaseHas('authentication_sessions', [
            'id' => $sessionId,
            'user_id' => $user->id,
            'school_id' => null,
            'revoked_at' => null,
        ]);

        return [$user->fresh(), $token, $sessionId];
    }

    private function platformJwtClaims(string $token): array
    {
        $segments = explode('.', $token);

        $this->assertCount(3, $segments);

        $payload = strtr($segments[1], '-_', '+/');
        $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);

        $decoded = base64_decode($payload, true);

        $this->assertIsString($decoded);

        $claims = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($claims);

        return $claims;
    }

    private function revokePlatformTestSession(string $sessionId): void
    {
        $this->assertSame(
            1,
            DB::table('authentication_sessions')
                ->where('id', $sessionId)
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => now(),
                    'revocation_reason' => 'security_test_revocation',
                    'updated_at' => now(),
                ])
        );
    }

    private function platformUser(): User
    {
        return User::create([
            'id' => (string) Str::uuid(),

            'school_id' => null,

            'role_id' => $this->platformRoleId,

            'username' => 'platform.owner.'
                .Str::lower(
                    Str::random(6)
                ),

            'password_hash' => Hash::make(
                'Correct#Platform99'
            ),

            'email' => 'platform-'
                .Str::lower(
                    Str::random(6)
                )
                .'@example.test',

            'first_name' => 'Platform',

            'last_name' => 'Owner',

            'active' => true,

            'first_login' => true,

            'temporary_password' => true,

            'temporary_password_expires_at' => now()->addHour(),

            'force_password_reset_at' => now(),

            'auth_generation' => 1,

            'is_deleted' => false,
        ]);
    }

    public function test_br03_business_routes_reject_invalid_signature(): void
    {
        [, $token] = $this->businessLifecycleSession();
        $segments = explode('.', $token);
        $this->assertCount(3, $segments);
        $segments[2][0] = $segments[2][0] === 'A' ? 'B' : 'A';
        $invalid = implode('.', $segments);
        $this->assertNotSame($token, $invalid);
        $this->assertSame($this->platformJwtClaims($token), $this->platformJwtClaims($invalid));
        $this->assertBusinessLifecycleAccess($invalid, 401);
        $this->assertBusinessLifecycleAccess($token, 200);
    }

    public function test_br04_business_routes_reject_revoked_session(): void
    {
        [, $token, $sessionId] = $this->businessLifecycleSession();
        $this->revokePlatformTestSession($sessionId);
        $this->assertBusinessLifecycleAccess($token, 401);
    }

    public function test_br05_business_routes_reject_missing_session(): void
    {
        [, $token, $sessionId] = $this->businessLifecycleSession();
        $this->assertSame(1, DB::table('authentication_sessions')->where('id', $sessionId)->delete());
        $this->assertDatabaseMissing('authentication_sessions', ['id' => $sessionId]);
        $this->assertBusinessLifecycleAccess($token, 401);
    }

    public function test_br06_business_routes_reject_rotated_token(): void
    {
        [$user, $token, $sessionId] = $this->businessLifecycleSession();
        $replacement = $this->withToken($token)->postJson('/api/auth/refresh')->assertOk()->json('data.token');
        $this->assertIsString($replacement);
        $this->assertNotSame($token, $replacement);
        $claims = $this->platformJwtClaims($replacement);
        $this->assertSame($user->id, $claims['sub']);
        $this->assertNotSame($this->platformJwtClaims($token)['jti'], $claims['jti']);
        $this->assertDatabaseHas('authentication_sessions', [
            'id' => $sessionId,
            'user_id' => $user->id,
            'token_jti_hash' => app(PlatformSessionService::class)->fingerprint($claims['jti']),
            'revoked_at' => null,
        ]);
        $this->assertBusinessLifecycleAccess($token, 401);
        $this->assertBusinessLifecycleAccess($replacement, 200);
    }

    public function test_br07_business_routes_reject_foreign_session_owner(): void
    {
        [$user, $token, $sessionId] = $this->businessLifecycleSession();
        $other = $this->platformUser();
        $this->assertNotSame($user->id, $other->id);
        $fingerprint = app(PlatformSessionService::class)->fingerprint($this->platformJwtClaims($token)['jti']);
        $this->assertSame(1, DB::table('authentication_sessions')->where('id', $sessionId)->update(['user_id' => $other->id]));
        $this->assertDatabaseHas('authentication_sessions', [
            'id' => $sessionId,
            'user_id' => $other->id,
            'school_id' => null,
            'token_jti_hash' => $fingerprint,
            'revoked_at' => null,
        ]);
        $this->assertBusinessLifecycleAccess($token, 401);
        $this->assertSame(1, DB::table('authentication_sessions')->where('id', $sessionId)->update(['user_id' => $user->id]));
        $this->assertBusinessLifecycleAccess($token, 200);
    }

    public function test_br08_business_routes_reject_forced_reset(): void
    {
        [$user, $token, $sessionId] = $this->businessLifecycleSession();
        $this->assertSame(1, DB::table('users')->where('id', $user->id)->update(['force_password_reset_at' => now()]));
        $this->assertNotNull($user->fresh()->force_password_reset_at);
        $this->assertDatabaseHas('authentication_sessions', ['id' => $sessionId, 'revoked_at' => null]);
        $this->assertBusinessLifecycleAccess($token, 401);
    }

    public function test_br09_business_routes_reject_token_after_owner_recovery(): void
    {
        [$user, $token, $sessionId] = $this->businessLifecycleSession();
        $this->assertSame(1, User::query()->where('role_id', $user->role_id)->count(), 'Recovery requires a sole owner fixture.');
        $generation = (int) $user->auth_generation;
        app(PlatformOwnerPasswordRecovery::class)->recover($user->email, 'Recovery#Business99');
        $user->refresh();
        $this->assertSame($generation + 1, (int) $user->auth_generation);
        $this->assertTrue(Hash::check('Recovery#Business99', $user->password_hash));
        $this->assertTrue($user->first_login);
        $this->assertTrue($user->temporary_password);
        $this->assertDatabaseHas('authentication_sessions', ['id' => $sessionId, 'revocation_reason' => 'platform_owner_password_recovery']);
        $this->assertNotNull(DB::table('authentication_sessions')->where('id', $sessionId)->value('revoked_at'));
        $this->assertBusinessLifecycleAccess($token, 401);
    }

    private function businessLifecycleSession(): array
    {
        foreach (['access_administrator_portal', 'access_platform_administration', 'view_platform_dashboard', 'view_admin_tasks', 'manage_school_lifecycle'] as $name) {
            $permission = DB::table('permissions')->where('permission_name', $name)->value('id');
            $this->assertNotNull($permission, 'Required migrated permission: '.$name);
            if (DB::table('role_permissions')->where('role_id', $this->platformRoleId)->where('permission_id', $permission)->exists() === false) {
                DB::table('role_permissions')->insert([
                    'id' => (string) Str::uuid(),
                    'role_id' => $this->platformRoleId,
                    'permission_id' => $permission,
                    'created_at' => now(),
                ]);
            }
        }
        $session = $this->authenticatedPlatformSession();
        $this->assertBusinessLifecycleAccess($session[1], 200);

        return $session;
    }

    private function assertBusinessLifecycleAccess(string $token, int $status): void
    {
        foreach (['/api/admin/dashboard/platform', '/api/admin/platform/tasks', '/api/admin/platform/schools'] as $endpoint) {
            $response = $this->withToken($token)->getJson($endpoint)->assertStatus($status);
            if ($status === 401) {
                $response->assertExactJson(['success' => false, 'message' => 'Unauthenticated.']);
            } else {
                $response->assertJsonPath('success', true);
            }
        }
    }

    private function systemRole(
        string $name
    ): string {
        $roleId = DB::table('roles')
            ->where(
                'role_name',
                $name
            )
            ->whereNull(
                'school_id'
            )
            ->where(
                'system_role',
                true
            )
            ->where(
                'active',
                true
            )
            ->value('id');

        if (! $roleId) {
            throw new RuntimeException(
                "Required system role [{$name}] was not found."
            );
        }

        return (string) $roleId;
    }
}

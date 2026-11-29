<?php

namespace Tests\Feature;

use App\Mail\SchoolAdminActivationOtpMail;
use App\Models\AuthenticationChallenge;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Auth\AccountLockoutService;
use App\Services\Auth\AuthenticationCredentialBindingService;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class SchoolAdminActivationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => str_repeat('a', 64),
        ]);
    }

    public function test_school_otp_delivery_rejects_changed_password(): void
    {
        $this->assertSchoolOtpDeliveryMutationRejected('password');
    }

    public function test_school_otp_delivery_rejects_changed_generation(): void
    {
        $this->assertSchoolOtpDeliveryMutationRejected('generation');
    }

    public function test_school_otp_delivery_rejects_changed_email(): void
    {
        $this->assertSchoolOtpDeliveryMutationRejected('email');
    }

    public function test_school_otp_delivery_rejects_changed_invitation_generation(): void
    {
        $this->assertSchoolOtpDeliveryMutationRejected('invitation');
    }

    public function test_school_otp_delivery_rejects_new_account_lock(): void
    {
        $this->assertSchoolOtpDeliveryMutationRejected('lock');
    }

    public function test_school_otp_delivery_rejects_suspended_account(): void
    {
        $this->assertSchoolOtpDeliveryMutationRejected('suspension');
    }

    public function test_school_otp_delivery_rejects_deleted_account(): void
    {
        $this->assertSchoolOtpDeliveryMutationRejected('deletion');
    }

    private function assertSchoolOtpDeliveryMutationRejected(string $mutation): void
    {
        $this->freezeSecond();

        [$school, $role] = $this->schoolFixture();

        $password = 'TemporaryDeliverySecurity123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $password,
            ['invitation_generation' => 1]
        );

        $deliveryReached = false;
        $stateDuringDelivery = null;
        $challengeId = null;

        Mail::shouldReceive('to')
            ->once()
            ->with($user->email)
            ->andReturnSelf();

        Mail::shouldReceive('send')
            ->once()
            ->with(\Mockery::type(SchoolAdminActivationOtpMail::class))
            ->andReturnUsing(function () use (
                $user,
                $school,
                $mutation,
                &$deliveryReached,
                &$stateDuringDelivery,
                &$challengeId
            ) {
                $challenge = AuthenticationChallenge::query()
                    ->where('user_id', $user->id)
                    ->where('school_id', $school->id)
                    ->where('purpose', 'first_login')
                    ->whereNull('consumed_at')
                    ->sole();

                $challengeId = $challenge->id;

                $this->assertSame(
                    0,
                    DB::table('authentication_sessions')
                        ->where('user_id', $user->id)
                        ->count()
                );

                $current = $user->fresh();

                $changes = match ($mutation) {
                    'password' => [
                        'password_hash' => Hash::make('RotatedDeliverySecurity123!'),
                    ],
                    'generation' => [
                        'auth_generation' => (int) $current->auth_generation + 1,
                    ],
                    'email' => [
                        'email' => 'rotated-'.Str::lower(Str::random(12)).'@example.test',
                    ],
                    'invitation' => [
                        'invitation_generation' => (int) $current->invitation_generation + 1,
                    ],
                    'lock' => [
                        'failed_login_attempts' => 5,
                        'last_failed_login' => now(),
                        'account_locked_until' => now()->addMinutes(15),
                    ],
                    'suspension' => [
                        'suspended_at' => now(),
                    ],
                    'deletion' => [
                        'is_deleted' => true,
                    ],
                    default => throw new \LogicException('Unknown mutation.'),
                };

                $before = $this->schoolOtpDeliverySecurityState($user);

                $this->assertSame(
                    1,
                    DB::table('users')
                        ->where('id', $user->id)
                        ->update($changes)
                );

                $stateDuringDelivery = $this->schoolOtpDeliverySecurityState($user);

                $this->assertNotSame($before, $stateDuringDelivery);

                $deliveryReached = true;

                return null;
            });

        $response = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => $password,
        ]);

        $this->assertTrue($deliveryReached);
        $this->assertNotNull($challengeId);
        $this->assertNotNull($stateDuringDelivery);

        $this->assertSame(
            $stateDuringDelivery,
            $this->schoolOtpDeliverySecurityState($user),
            'OTP delivery must not overwrite newer account security state.'
        );

        $response->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('challenge_token')
            ->assertJsonMissingPath('data.challenge_token')
            ->assertJsonMissingPath('data.activation_token');

        $challenge = AuthenticationChallenge::query()
            ->whereKey($challengeId)
            ->firstOrFail();

        $this->assertNotNull($challenge->consumed_at);

        $this->assertSame(
            0,
            AuthenticationChallenge::query()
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

    public function test_school_otp_delivery_preserves_newer_failed_attempt(): void
    {
        $this->freezeSecond();

        [$school, $role] = $this->schoolFixture();

        $password = 'TemporaryDeliverySecurity123!';

        $user = $this->schoolAdmin($school, $role, $password);

        $deliveryReached = false;
        $stateDuringDelivery = null;

        Mail::shouldReceive('to')
            ->once()
            ->with($user->email)
            ->andReturnSelf();

        Mail::shouldReceive('send')
            ->once()
            ->with(\Mockery::type(SchoolAdminActivationOtpMail::class))
            ->andReturnUsing(function () use (
                $user,
                &$deliveryReached,
                &$stateDuringDelivery
            ) {
                $this->assertTrue(
                    app(AccountLockoutService::class)
                        ->recordFailure($user->fresh())
                );

                $this->assertSame(
                    1,
                    (int) $user->fresh()->failed_login_attempts
                );

                $stateDuringDelivery = $this->schoolOtpDeliverySecurityState($user);
                $deliveryReached = true;

                return null;
            });

        $response = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => $password,
        ]);

        $this->assertTrue($deliveryReached);
        $this->assertNotNull($stateDuringDelivery);

        $this->assertSame(
            $stateDuringDelivery,
            $this->schoolOtpDeliverySecurityState($user)
        );

        $response->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.authenticated', false)
            ->assertJsonMissingPath('data.token');

        $this->assertNull($user->fresh()->account_locked_until);

        $this->assertSame(
            1,
            AuthenticationChallenge::query()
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

    public function test_school_otp_delivery_send_failure_consumes_challenge(): void
    {
        [$school, $role] = $this->schoolFixture();

        $password = 'TemporaryDeliverySecurity123!';

        $user = $this->schoolAdmin($school, $role, $password);

        $deliveryReached = false;
        $challengeId = null;

        Mail::shouldReceive('to')
            ->once()
            ->with($user->email)
            ->andReturnSelf();

        Mail::shouldReceive('send')
            ->once()
            ->with(\Mockery::type(SchoolAdminActivationOtpMail::class))
            ->andReturnUsing(function () use (
                $user,
                &$deliveryReached,
                &$challengeId
            ) {
                $challengeId = AuthenticationChallenge::query()
                    ->where('user_id', $user->id)
                    ->where('purpose', 'first_login')
                    ->whereNull('consumed_at')
                    ->sole()
                    ->id;

                $deliveryReached = true;

                throw new \RuntimeException('Private school mail transport failure.');
            });

        $response = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => $password,
        ]);

        $this->assertTrue($deliveryReached);
        $this->assertNotNull($challengeId);

        $response->assertServiceUnavailable()
            ->assertJsonPath('success', false)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.challenge_token')
            ->assertJsonMissingPath('data.otp');

        $this->assertStringNotContainsString(
            'Private school mail transport failure.',
            $response->getContent()
        );

        $this->assertNotNull(
            AuthenticationChallenge::query()
                ->whereKey($challengeId)
                ->firstOrFail()
                ->consumed_at
        );

        $this->assertSame(
            0,
            AuthenticationChallenge::query()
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

    public function test_school_otp_delivery_normal_flow_returns_challenge_only(): void
    {
        Mail::fake();

        [$school, $role] = $this->schoolFixture();

        $password = 'TemporaryDeliverySecurity123!';

        $user = $this->schoolAdmin($school, $role, $password);

        $response = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => $password,
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.authenticated', false)
            ->assertJsonPath('data.activation_required', true)
            ->assertJsonPath('data.purpose', 'first_login')
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        $this->assertNotEmpty($response->json('data.challenge_token'));

        Mail::assertSent(SchoolAdminActivationOtpMail::class, 1);

        $mail = Mail::sent(SchoolAdminActivationOtpMail::class)->sole();

        $challenge = AuthenticationChallenge::query()
            ->where('user_id', $user->id)
            ->where('school_id', $school->id)
            ->whereNull('consumed_at')
            ->sole();

        $this->assertSame(
            $challenge->id,
            $response->json('data.challenge_id')
        );

        $this->assertTrue(Hash::check($mail->otp, $challenge->otp_hash));
        $this->assertFalse($challenge->isExpired());

        $this->assertSame(
            0,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->count()
        );
    }

    private function schoolOtpDeliverySecurityState(User $user): array
    {
        return (array) DB::table('users')
            ->where('id', $user->id)
            ->first([
                'password_hash',
                'auth_generation',
                'invitation_generation',
                'email',
                'email_verified_at',
                'first_login',
                'temporary_password',
                'temporary_password_expires_at',
                'force_password_reset_at',
                'activated_at',
                'active',
                'is_deleted',
                'suspended_at',
                'failed_login_attempts',
                'last_failed_login',
                'account_locked_until',
                'last_login',
            ]);
    }

    public function test_school_otp_rejects_invalid_binding_legacy_challenge(): void
    {
        $this->assertInvalidSchoolOtpBindingRejected('legacy');
    }

    public function test_school_otp_rejects_invalid_binding_missing_generation(): void
    {
        $this->assertInvalidSchoolOtpBindingRejected('missing_generation');
    }

    public function test_school_otp_rejects_invalid_binding_missing_fingerprint(): void
    {
        $this->assertInvalidSchoolOtpBindingRejected('missing_fingerprint');
    }

    public function test_school_otp_rejects_invalid_binding_zero_generation(): void
    {
        $this->assertInvalidSchoolOtpBindingRejected('zero_generation');
    }

    public function test_school_otp_rejects_invalid_binding_mismatched_generation(): void
    {
        $this->assertInvalidSchoolOtpBindingRejected('mismatched_generation');
    }

    public function test_school_otp_rejects_invalid_binding_malformed_fingerprint(): void
    {
        $this->assertInvalidSchoolOtpBindingRejected('malformed_fingerprint');
    }

    public function test_school_otp_rejects_invalid_binding_tampered_fingerprint(): void
    {
        $this->assertInvalidSchoolOtpBindingRejected('tampered_fingerprint');
    }

    private function assertInvalidSchoolOtpBindingRejected(string $mutation): void
    {
        Mail::fake();

        $this->freezeSecond();

        [$school, $role] = $this->schoolFixture();

        $password = 'TemporaryInvalidBinding123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $password,
            ['invitation_generation' => 1]
        );

        $login = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => $password,
        ]);

        $login->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.authenticated', false)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.credential_fingerprint')
            ->assertJsonMissingPath('data.auth_generation');

        Mail::assertSent(SchoolAdminActivationOtpMail::class, 1);

        $mail = Mail::sent(SchoolAdminActivationOtpMail::class)->sole();

        $challengeId = $login->json('data.challenge_id');
        $challengeToken = $login->json('data.challenge_token');

        $this->assertIsString($challengeId);
        $this->assertNotEmpty($challengeId);
        $this->assertIsString($challengeToken);
        $this->assertNotEmpty($challengeToken);

        $challenge = AuthenticationChallenge::findOrFail($challengeId);

        $user->refresh();

        $this->assertSame($user->id, $challenge->user_id);
        $this->assertSame($school->id, $challenge->school_id);
        $this->assertSame('first_login', $challenge->purpose);
        $this->assertNull($challenge->consumed_at);
        $this->assertFalse($challenge->isExpired());
        $this->assertFalse($user->temporaryPasswordExpired());
        $this->assertTrue(Hash::check($mail->otp, $challenge->otp_hash));

        $binding = app(AuthenticationCredentialBindingService::class);

        $this->assertTrue($binding->matches($challenge, $user));

        $originalFingerprint = $challenge->credential_fingerprint;

        $this->assertIsString($originalFingerprint);
        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f]{64}\z/',
            $originalFingerprint
        );

        $tamperedFingerprint = (
            $originalFingerprint[0] === 'a' ? 'b' : 'a'
        ).substr($originalFingerprint, 1);

        $this->assertNotSame(
            $originalFingerprint,
            $tamperedFingerprint
        );

        $changes = match ($mutation) {
            'legacy' => [
                'auth_generation' => null,
                'credential_fingerprint' => null,
            ],
            'missing_generation' => [
                'auth_generation' => null,
            ],
            'missing_fingerprint' => [
                'credential_fingerprint' => null,
            ],
            'zero_generation' => [
                'auth_generation' => 0,
            ],
            'mismatched_generation' => [
                'auth_generation' => (int) $user->auth_generation + 1,
            ],
            'malformed_fingerprint' => [
                'credential_fingerprint' => str_repeat('z', 64),
            ],
            'tampered_fingerprint' => [
                'credential_fingerprint' => $tamperedFingerprint,
            ],
            default => throw new \LogicException('Unknown binding mutation.'),
        };

        $this->assertSame(
            1,
            DB::table('authentication_challenges')
                ->where('id', $challengeId)
                ->where('user_id', $user->id)
                ->where('school_id', $school->id)
                ->update($changes)
        );

        $challenge->refresh();

        foreach ($changes as $attribute => $value) {
            $this->assertSame($value, $challenge->{$attribute});
        }

        $this->assertFalse($binding->matches($challenge, $user));

        $this->assertTrue(Hash::check($mail->otp, $challenge->otp_hash));
        $this->assertNull($challenge->consumed_at);
        $this->assertFalse($challenge->isExpired());

        $expectedState = $this->schoolOtpDeliverySecurityState($user);

        $expectedChallenge = $challenge->getRawOriginal();

        $response = $this->postJson(
            '/api/auth/first-login/verify-otp',
            [
                'challenge_id' => $challengeId,
                'challenge_token' => $challengeToken,
                'otp' => $mail->otp,
            ]
        );

        $response->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Verification failed.')
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('activation_token')
            ->assertJsonMissingPath('data.activation_token')
            ->assertJsonMissingPath('credential_fingerprint')
            ->assertJsonMissingPath('data.credential_fingerprint')
            ->assertJsonMissingPath('auth_generation')
            ->assertJsonMissingPath('data.auth_generation');

        $this->assertSame(
            $expectedState,
            $this->schoolOtpDeliverySecurityState($user)
        );

        $current = AuthenticationChallenge::findOrFail($challengeId);

        $this->assertSame('first_login', $current->purpose);

        foreach ([
            'user_id',
            'school_id',
            'purpose',
            'otp_hash',
            'challenge_nonce_hash',
            'consumed_at',
            'expires_at',
            'failed_attempts',
            'auth_generation',
            'credential_fingerprint',
        ] as $attribute) {
            $this->assertSame(
                $expectedChallenge[$attribute],
                $current->getRawOriginal($attribute)
            );
        }

        $this->assertNull($user->fresh()->activated_at);

        $this->assertSame(
            0,
            DB::table('authentication_challenges')
                ->where('user_id', $user->id)
                ->where('school_id', $school->id)
                ->where('purpose', 'activation')
                ->count()
        );

        $this->assertSame(
            0,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->count()
        );
    }

    public function test_school_activation_rejects_invalid_binding_legacy_challenge(): void
    {
        $this->assertInvalidSchoolActivationBindingRejected('legacy');
    }

    public function test_school_activation_rejects_invalid_binding_missing_generation(): void
    {
        $this->assertInvalidSchoolActivationBindingRejected('missing_generation');
    }

    public function test_school_activation_rejects_invalid_binding_missing_fingerprint(): void
    {
        $this->assertInvalidSchoolActivationBindingRejected('missing_fingerprint');
    }

    public function test_school_activation_rejects_invalid_binding_zero_generation(): void
    {
        $this->assertInvalidSchoolActivationBindingRejected('zero_generation');
    }

    public function test_school_activation_rejects_invalid_binding_mismatched_generation(): void
    {
        $this->assertInvalidSchoolActivationBindingRejected('mismatched_generation');
    }

    public function test_school_activation_rejects_invalid_binding_malformed_fingerprint(): void
    {
        $this->assertInvalidSchoolActivationBindingRejected('malformed_fingerprint');
    }

    public function test_school_activation_rejects_invalid_binding_tampered_fingerprint(): void
    {
        $this->assertInvalidSchoolActivationBindingRejected('tampered_fingerprint');
    }

    private function assertInvalidSchoolActivationBindingRejected(string $mutation): void
    {
        Mail::fake();

        $this->freezeSecond();

        [$school, $role] = $this->schoolFixture();

        $temporaryPassword = 'TemporaryInvalidActivation123!';
        $permanentPassword = 'PermanentInvalidActivation123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $temporaryPassword,
            ['invitation_generation' => 1]
        );

        $login = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => $temporaryPassword,
        ]);

        $login->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.authenticated', false)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.credential_fingerprint')
            ->assertJsonMissingPath('data.auth_generation');

        Mail::assertSent(SchoolAdminActivationOtpMail::class, 1);

        $mail = Mail::sent(SchoolAdminActivationOtpMail::class)->sole();

        $challengeId = $login->json('data.challenge_id');
        $challengeToken = $login->json('data.challenge_token');

        $this->assertIsString($challengeId);
        $this->assertNotEmpty($challengeId);
        $this->assertIsString($challengeToken);
        $this->assertNotEmpty($challengeToken);

        $challenge = AuthenticationChallenge::findOrFail($challengeId);

        $user->refresh();

        $binding = app(AuthenticationCredentialBindingService::class);

        $this->assertSame($user->id, $challenge->user_id);
        $this->assertSame($school->id, $challenge->school_id);
        $this->assertSame('first_login', $challenge->purpose);
        $this->assertNull($challenge->consumed_at);
        $this->assertFalse($challenge->isExpired());
        $this->assertTrue(Hash::check($mail->otp, $challenge->otp_hash));
        $this->assertTrue($binding->matches($challenge, $user));

        $verified = $this->postJson(
            '/api/auth/first-login/verify-otp',
            [
                'challenge_id' => $challengeId,
                'challenge_token' => $challengeToken,
                'otp' => $mail->otp,
            ]
        );

        $verified->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.authenticated', false)
            ->assertJsonPath('data.challenge_id', $challengeId)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.credential_fingerprint')
            ->assertJsonMissingPath('data.auth_generation');

        $activationToken = $verified->json('data.activation_token');

        $this->assertIsString($activationToken);
        $this->assertNotEmpty($activationToken);

        $challenge->refresh();
        $user->refresh();

        $this->assertSame('activation', $challenge->purpose);
        $this->assertSame($user->id, $challenge->user_id);
        $this->assertSame($school->id, $challenge->school_id);
        $this->assertNull($challenge->consumed_at);
        $this->assertFalse($challenge->isExpired());
        $this->assertFalse($user->temporaryPasswordExpired());
        $this->assertTrue($user->requiresPasswordReset());
        $this->assertNull($user->activated_at);
        $this->assertTrue($binding->matches($challenge, $user));

        $this->assertTrue(hash_equals(
            $challenge->challenge_nonce_hash,
            hash_hmac(
                'sha256',
                $activationToken,
                (string) config('app.key')
            )
        ));

        $originalFingerprint = $challenge->credential_fingerprint;

        $this->assertIsString($originalFingerprint);
        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f]{64}\z/',
            $originalFingerprint
        );

        $tamperedFingerprint = (
            $originalFingerprint[0] === 'a' ? 'b' : 'a'
        ).substr($originalFingerprint, 1);

        $this->assertNotSame(
            $originalFingerprint,
            $tamperedFingerprint
        );

        $changes = match ($mutation) {
            'legacy' => [
                'auth_generation' => null,
                'credential_fingerprint' => null,
            ],
            'missing_generation' => [
                'auth_generation' => null,
            ],
            'missing_fingerprint' => [
                'credential_fingerprint' => null,
            ],
            'zero_generation' => [
                'auth_generation' => 0,
            ],
            'mismatched_generation' => [
                'auth_generation' => (int) $user->auth_generation + 1,
            ],
            'malformed_fingerprint' => [
                'credential_fingerprint' => str_repeat('z', 64),
            ],
            'tampered_fingerprint' => [
                'credential_fingerprint' => $tamperedFingerprint,
            ],
            default => throw new \LogicException('Unknown binding mutation.'),
        };

        $originalChallenge = $challenge->getRawOriginal();

        $this->assertSame(
            1,
            DB::table('authentication_challenges')
                ->where('id', $challengeId)
                ->where('user_id', $user->id)
                ->where('school_id', $school->id)
                ->update($changes)
        );

        $challenge->refresh();

        foreach ($changes as $attribute => $value) {
            $this->assertSame($value, $challenge->{$attribute});
        }

        $this->assertSame(
            array_replace($originalChallenge, $changes),
            $challenge->getRawOriginal()
        );

        $this->assertFalse($binding->matches($challenge, $user));
        $this->assertNull($challenge->consumed_at);
        $this->assertFalse($challenge->isExpired());

        $expectedUser = $user->fresh()->getRawOriginal();
        $expectedChallenge = $challenge->getRawOriginal();

        $expectedChallenges = DB::table('authentication_challenges')
            ->where('user_id', $user->id)
            ->where('school_id', $school->id)
            ->orderBy('id')
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();

        $this->assertSame(
            0,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->count()
        );

        $response = $this->postJson(
            '/api/auth/first-login/activate',
            [
                'challenge_id' => $challengeId,
                'activation_token' => $activationToken,
                'password' => $permanentPassword,
                'password_confirmation' => $permanentPassword,
            ]
        );

        $response->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Activation failed.')
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('activation_token')
            ->assertJsonMissingPath('data.activation_token')
            ->assertJsonMissingPath('session_id')
            ->assertJsonMissingPath('data.session_id')
            ->assertJsonMissingPath('credential_fingerprint')
            ->assertJsonMissingPath('data.credential_fingerprint')
            ->assertJsonMissingPath('auth_generation')
            ->assertJsonMissingPath('data.auth_generation');

        $currentUser = $user->fresh();

        $this->assertSame(
            $expectedUser,
            $currentUser->getRawOriginal()
        );

        $this->assertTrue(
            Hash::check($temporaryPassword, $currentUser->password_hash)
        );

        $this->assertFalse(
            Hash::check($permanentPassword, $currentUser->password_hash)
        );

        $this->assertTrue($currentUser->requiresPasswordReset());
        $this->assertNull($currentUser->activated_at);

        $currentChallenge = AuthenticationChallenge::findOrFail($challengeId);

        $this->assertSame(
            $expectedChallenge,
            $currentChallenge->getRawOriginal()
        );

        $this->assertSame('activation', $currentChallenge->purpose);
        $this->assertNull($currentChallenge->consumed_at);

        $this->assertSame(
            $expectedChallenges,
            DB::table('authentication_challenges')
                ->where('user_id', $user->id)
                ->where('school_id', $school->id)
                ->orderBy('id')
                ->get()
                ->map(fn ($row): array => (array) $row)
                ->all()
        );

        $this->assertSame(
            0,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->count()
        );
    }

    public function test_stale_school_challenge_rejects_changed_generation(): void
    {
        $this->assertStaleSchoolCredentialRejected('otp', 'generation');
    }

    public function test_stale_school_challenge_rejects_changed_password(): void
    {
        $this->assertStaleSchoolCredentialRejected('otp', 'password');
    }

    public function test_stale_school_challenge_rejects_changed_email(): void
    {
        $this->assertStaleSchoolCredentialRejected('otp', 'email');
    }

    public function test_stale_school_challenge_rejects_changed_invitation_generation(): void
    {
        $this->assertStaleSchoolCredentialRejected('otp', 'invitation');
    }

    public function test_stale_school_activation_rejects_changed_generation(): void
    {
        $this->assertStaleSchoolCredentialRejected('activation', 'generation');
    }

    public function test_stale_school_activation_rejects_changed_password(): void
    {
        $this->assertStaleSchoolCredentialRejected('activation', 'password');
    }

    public function test_stale_school_activation_rejects_changed_email(): void
    {
        $this->assertStaleSchoolCredentialRejected('activation', 'email');
    }

    public function test_stale_school_activation_rejects_changed_invitation_generation(): void
    {
        $this->assertStaleSchoolCredentialRejected('activation', 'invitation');
    }

    public function test_stale_school_challenge_rejects_expired_temporary_password(): void
    {
        $this->assertStaleSchoolCredentialRejected('otp', 'expiry');
    }

    public function test_school_activation_session_race_rejects_changed_generation(): void
    {
        $this->assertSchoolActivationSessionRaceRejected('generation');
    }

    public function test_school_activation_session_race_rejects_changed_password(): void
    {
        $this->assertSchoolActivationSessionRaceRejected('password');
    }

    public function test_school_activation_session_race_rejects_suspended_account(): void
    {
        $this->assertSchoolActivationSessionRaceRejected('suspension');
    }

    public function test_school_activation_session_race_rejects_deleted_account(): void
    {
        $this->assertSchoolActivationSessionRaceRejected('deletion');
    }

    private function assertSchoolActivationSessionRaceRejected(string $mutation): void
    {
        Mail::fake();

        $this->freezeSecond();

        [$school, $role] = $this->schoolFixture();

        $temporaryPassword = 'TemporarySchoolRace123!';
        $permanentPassword = 'PermanentSchoolRace123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $temporaryPassword
        );

        $login = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => $temporaryPassword,
        ]);

        $login->assertStatus(202)
            ->assertJsonPath('data.authenticated', false)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        Mail::assertSent(SchoolAdminActivationOtpMail::class, 1);

        $mail = Mail::sent(SchoolAdminActivationOtpMail::class)->sole();

        $challengeId = $login->json('data.challenge_id');
        $challengeToken = $login->json('data.challenge_token');

        $this->assertIsString($challengeId);
        $this->assertNotEmpty($challengeId);
        $this->assertIsString($challengeToken);
        $this->assertNotEmpty($challengeToken);

        $verification = $this->postJson(
            '/api/auth/first-login/verify-otp',
            [
                'challenge_id' => $challengeId,
                'challenge_token' => $challengeToken,
                'otp' => $mail->otp,
            ]
        );

        $verification->assertStatus(202)
            ->assertJsonPath('data.authenticated', false)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        $activationToken = $verification->json('data.activation_token');

        $this->assertIsString($activationToken);
        $this->assertNotEmpty($activationToken);

        $challenge = AuthenticationChallenge::findOrFail($challengeId);

        $this->assertSame($user->id, $challenge->user_id);
        $this->assertSame($school->id, $challenge->school_id);
        $this->assertSame('activation', $challenge->purpose);
        $this->assertNull($challenge->consumed_at);

        $boundaryReached = false;
        $expectedState = null;
        $transactionLevel = DB::transactionLevel();

        $securityState = static function () use ($user): array {
            return (array) DB::table('users')
                ->where('id', $user->id)
                ->first([
                    'password_hash',
                    'auth_generation',
                    'invitation_generation',
                    'active',
                    'is_deleted',
                    'suspended_at',
                    'first_login',
                    'temporary_password',
                    'temporary_password_expires_at',
                    'force_password_reset_at',
                    'activated_at',
                    'email_verified_at',
                    'failed_login_attempts',
                    'account_locked_until',
                    'last_login',
                ]);
        };

        Event::listen(
            TransactionCommitted::class,
            function ($event) use (
                $user,
                $challengeId,
                $mutation,
                $permanentPassword,
                $transactionLevel,
                $securityState,
                &$boundaryReached,
                &$expectedState
            ): void {
                if (
                    $boundaryReached
                    || $event->connection !== DB::connection()
                    || $event->connection->transactionLevel() !== $transactionLevel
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

                $current = User::findOrFail($user->id);

                $this->assertFalse($current->first_login);
                $this->assertFalse($current->temporary_password);
                $this->assertNotNull($current->activated_at);
                $this->assertTrue(
                    Hash::check($permanentPassword, $current->password_hash)
                );

                $changes = match ($mutation) {
                    'generation' => [
                        'auth_generation' => $current->auth_generation + 1,
                    ],
                    'password' => [
                        'password_hash' => Hash::make('RotatedSchoolRace123!'),
                    ],
                    'suspension' => [
                        'suspended_at' => now(),
                    ],
                    'deletion' => [
                        'is_deleted' => true,
                    ],
                    default => throw new \LogicException('Unknown mutation.'),
                };

                $this->assertSame(
                    1,
                    DB::table('users')
                        ->where('id', $user->id)
                        ->update($changes)
                );

                $expectedState = $securityState();
            }
        );

        $response = $this->postJson('/api/auth/first-login/activate', [
            'challenge_id' => $challengeId,
            'activation_token' => $activationToken,
            'password' => $permanentPassword,
            'password_confirmation' => $permanentPassword,
        ]);

        $this->assertTrue(
            $boundaryReached,
            'The activation-to-JWT transaction boundary was not reached.'
        );

        $this->assertNotNull($expectedState);

        $response->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        $this->assertSame($expectedState, $securityState());

        $this->assertNotNull(
            AuthenticationChallenge::findOrFail($challengeId)->consumed_at
        );

        $this->assertSame(
            0,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->count()
        );
    }

    private function assertStaleSchoolCredentialRejected(
        string $stage,
        string $mutation
    ): void {
        Mail::fake();

        $this->freezeSecond();

        [$school, $role] = $this->schoolFixture();

        $temporaryPassword = 'TemporarySchoolSecurity123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $temporaryPassword,
            [
                'invitation_generation' => 1,
                'temporary_password_expires_at' => now()->addMinutes(2),
            ]
        );

        $login = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => $temporaryPassword,
        ]);

        $login->assertStatus(202)
            ->assertJsonPath('data.authenticated', false)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        Mail::assertSent(SchoolAdminActivationOtpMail::class, 1);

        $mail = Mail::sent(SchoolAdminActivationOtpMail::class)->sole();

        $challengeId = $login->json('data.challenge_id');
        $challengeToken = $login->json('data.challenge_token');

        $challenge = AuthenticationChallenge::findOrFail($challengeId);

        $this->assertSame($user->id, $challenge->user_id);
        $this->assertSame($school->id, $challenge->school_id);
        $this->assertSame('first_login', $challenge->purpose);
        $this->assertNull($challenge->consumed_at);
        $this->assertTrue(Hash::check($mail->otp, $challenge->otp_hash));

        $otpPayload = [
            'challenge_id' => $challengeId,
            'challenge_token' => $challengeToken,
            'otp' => $mail->otp,
        ];

        $activationPayload = null;

        if ($stage === 'activation') {
            $verified = $this->postJson(
                '/api/auth/first-login/verify-otp',
                $otpPayload
            );

            $verified->assertStatus(202)
                ->assertJsonPath('data.authenticated', false)
                ->assertJsonMissingPath('token')
                ->assertJsonMissingPath('data.token');

            $this->assertSame('activation', $challenge->fresh()->purpose);

            $activationPayload = [
                'challenge_id' => $verified->json('data.challenge_id'),
                'activation_token' => $verified->json('data.activation_token'),
                'password' => 'PermanentSchoolSecurity123!',
                'password_confirmation' => 'PermanentSchoolSecurity123!',
            ];
        }

        $user->refresh();

        $changes = match ($mutation) {
            'generation' => [
                'auth_generation' => (int) $user->auth_generation + 1,
            ],
            'password' => [
                'password_hash' => Hash::make('RotatedSchoolSecurity123!'),
            ],
            'email' => [
                'email' => 'rotated-'.Str::lower(Str::random(12)).'@example.test',
            ],
            'invitation' => [
                'invitation_generation' => (int) $user->invitation_generation + 1,
            ],
            'expiry' => [],
            default => throw new \LogicException('Unknown credential mutation.'),
        };

        if ($mutation === 'expiry') {
            $this->travel(3)->minutes();

            $this->assertTrue($user->fresh()->temporaryPasswordExpired());
            $this->assertFalse($challenge->fresh()->isExpired());
        } else {
            $this->assertSame(
                1,
                DB::table('users')->where('id', $user->id)->update($changes)
            );
        }

        $columns = [
            'password_hash',
            'auth_generation',
            'invitation_generation',
            'email',
            'email_verified_at',
            'first_login',
            'temporary_password',
            'temporary_password_expires_at',
            'force_password_reset_at',
            'activated_at',
            'failed_login_attempts',
            'account_locked_until',
            'last_login',
        ];

        $expectedState = (array) DB::table('users')
            ->where('id', $user->id)
            ->first($columns);

        $response = $stage === 'otp'
            ? $this->postJson('/api/auth/first-login/verify-otp', $otpPayload)
            : $this->postJson('/api/auth/first-login/activate', $activationPayload);

        $response->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.activation_token');

        $this->assertSame(
            $expectedState,
            (array) DB::table('users')
                ->where('id', $user->id)
                ->first($columns)
        );

        $this->assertSame(
            0,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->count()
        );

        if ($stage === 'otp') {
            $this->assertSame('first_login', $challenge->fresh()->purpose);
        }

        $this->assertNull($user->fresh()->activated_at);
    }

    public function test_school_admin_with_temporary_password_does_not_receive_jwt_before_activation(): void
    {
        $school = School::create([
            'id' => (string) Str::uuid(),
            'school_name' => 'Activation Test School',
            'school_code' => 'ATS'.Str::upper(Str::random(8)),
            'login_prefix' => 'ATS',
            'active' => true,
            'is_deleted' => false,
            'lifecycle_state' => 'active',
            'lifecycle_version' => 1,
            'timezone' => 'Africa/Nairobi',
            'locale' => 'en',
        ]);

        $role = Role::query()
            ->where('role_name', 'School Admin')
            ->whereNull('school_id')
            ->where('system_role', true)
            ->where('active', true)
            ->firstOrFail();

        $password = 'TemporaryPass123!';

        $user = User::create([
            'id' => (string) Str::uuid(),
            'school_id' => $school->id,
            'role_id' => $role->id,
            'username' => 'school.admin.'.Str::lower(Str::random(6)),
            'password_hash' => Hash::make($password),
            'email' => 'school-admin-'.Str::lower(Str::random(6)).'@example.test',
            'first_name' => 'School',
            'last_name' => 'Administrator',
            'active' => true,
            'is_deleted' => false,
            'first_login' => true,
            'temporary_password' => true,
            'temporary_password_expires_at' => now()->addHours(24),
            'force_password_reset_at' => now(),
            'activated_at' => null,
            'auth_generation' => 1,
        ]);

        $response = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => $password,
        ]);

        /*
         * RED contract:
         *
         * A first-login School Admin must not receive a normal JWT merely
         * because the temporary credential is correct.
         *
         * The eventual implementation will return an activation challenge.
         */
        $response->assertStatus(202)
            ->assertJson([
                'success' => true,
            ])
            ->assertJsonPath('data.authenticated', false)
            ->assertJsonPath('data.activation_required', true)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');
    }

    public function test_first_login_school_admin_receives_school_bound_activation_challenge(): void
    {
        [$school, $role] = $this->schoolFixture();

        $password = 'TemporaryChallenge123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $password
        );

        $response = $this->postJson(
            '/api/auth/login',
            [
                'username' => $user->username,
                'password' => $password,
            ]
        );

        $response
            ->assertStatus(202)
            ->assertJsonPath(
                'data.authenticated',
                false
            )
            ->assertJsonPath(
                'data.activation_required',
                true
            )
            ->assertJsonPath(
                'data.purpose',
                'first_login'
            )
            ->assertJsonStructure([
                'data' => [
                    'challenge_id',
                    'challenge_token',
                    'purpose',
                    'authenticated',
                    'activation_required',
                    'expires_in',
                ],
            ])
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        $challengeId = $response->json(
            'data.challenge_id'
        );

        $challenge = DB::table('authentication_challenges')
            ->where(
                'id',
                $challengeId
            )
            ->first();

        $this->assertNotNull(
            $challenge
        );

        $this->assertSame(
            $user->id,
            $challenge->user_id
        );

        $this->assertSame(
            $school->id,
            $challenge->school_id
        );

        $this->assertSame(
            'first_login',
            $challenge->purpose
        );

        $this->assertNull(
            $challenge->consumed_at
        );
    }

    public function test_valid_first_login_otp_rotates_challenge_into_activation_credential(): void
    {
        [$school, $role] = $this->schoolFixture();

        $password = 'TemporaryOtp123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $password
        );

        $otp = '482731';
        $challengeToken = Str::random(64);

        $challenge = AuthenticationChallenge::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'school_id' => $school->id,
            ...app(AuthenticationCredentialBindingService::class)->attributesFor($user->fresh()),
            'otp_hash' => Hash::make($otp),
            'purpose' => 'first_login',
            'failed_attempts' => 0,
            'resend_count' => 0,
            'last_sent_at' => now(),
            'expires_at' => now()->addMinutes(10),
            'consumed_at' => null,
            'challenge_nonce_hash' => hash_hmac(
                'sha256',
                $challengeToken,
                (string) config('app.key')
            ),
            'ip_hash' => hash_hmac(
                'sha256',
                '127.0.0.1',
                (string) config('app.key')
            ),
            'user_agent_hash' => null,
        ]);

        $response = $this->postJson(
            '/api/auth/first-login/verify-otp',
            [
                'challenge_id' => $challenge->id,
                'challenge_token' => $challengeToken,
                'otp' => $otp,
            ]
        );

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
                'data.activation_required',
                true
            )
            ->assertJsonStructure([
                'data' => [
                    'challenge_id',
                    'activation_token',
                    'expires_in',
                    'authenticated',
                    'activation_required',
                ],
            ])
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        $fresh = $challenge->fresh();

        $this->assertSame(
            'activation',
            $fresh->purpose
        );

        $this->assertNull(
            $fresh->consumed_at
        );

        $this->assertFalse(
            Hash::check(
                $otp,
                $fresh->otp_hash
            )
        );
    }

    public function test_valid_activation_token_rotates_password_and_issues_jwt(): void
    {
        [$school, $role] = $this->schoolFixture();

        $temporaryPassword = 'TemporaryActivate123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $temporaryPassword
        );

        $activationToken = Str::random(64);

        $challenge = AuthenticationChallenge::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'school_id' => $school->id,
            ...app(AuthenticationCredentialBindingService::class)->attributesFor($user->fresh()),
            'otp_hash' => Hash::make(
                Str::random(64)
            ),
            'purpose' => 'activation',
            'failed_attempts' => 0,
            'resend_count' => 0,
            'last_sent_at' => now(),
            'expires_at' => now()->addMinutes(10),
            'consumed_at' => null,
            'challenge_nonce_hash' => hash_hmac(
                'sha256',
                $activationToken,
                (string) config('app.key')
            ),
            'ip_hash' => hash_hmac(
                'sha256',
                '127.0.0.1',
                (string) config('app.key')
            ),
            'user_agent_hash' => null,
        ]);

        $newPassword = 'PermanentSchoolAdmin123!';

        $response = $this->postJson(
            '/api/auth/first-login/activate',
            [
                'challenge_id' => $challenge->id,
                'activation_token' => $activationToken,
                'password' => $newPassword,
                'password_confirmation' => $newPassword,
            ]
        );

        $response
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
            ->assertJsonStructure([
                'token',
                'data' => [
                    'token',
                    'token_type',
                    'expires_in',
                    'authenticated',
                    'activation_required',
                ],
            ]);

        $freshUser = $user->fresh();

        $this->assertTrue(
            Hash::check(
                $newPassword,
                $freshUser->password_hash
            )
        );

        $this->assertFalse(
            Hash::check(
                $temporaryPassword,
                $freshUser->password_hash
            )
        );

        $this->assertFalse(
            (bool) $freshUser->first_login
        );

        $this->assertFalse(
            (bool) $freshUser->temporary_password
        );

        $this->assertNull(
            $freshUser->temporary_password_expires_at
        );

        $this->assertNull(
            $freshUser->force_password_reset_at
        );

        $this->assertNotNull(
            $freshUser->activated_at
        );

        $this->assertNotNull(
            $freshUser->email_verified_at
        );

        $this->assertNotNull(
            $challenge->fresh()->consumed_at
        );
    }

    public function test_activation_token_cannot_be_replayed(): void
    {
        [$school, $role] = $this->schoolFixture();

        $temporaryPassword = 'TemporaryReplay123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $temporaryPassword
        );

        [$challenge, $activationToken] = $this->activationChallenge(
            $user,
            $school
        );

        $payload = [
            'challenge_id' => $challenge->id,
            'activation_token' => $activationToken,
            'password' => 'PermanentReplay123!',
            'password_confirmation' => 'PermanentReplay123!',
        ];

        $this
            ->postJson(
                '/api/auth/first-login/activate',
                $payload
            )
            ->assertOk();

        $this
            ->postJson(
                '/api/auth/first-login/activate',
                $payload
            )
            ->assertUnauthorized();

        $this->assertNotNull(
            $challenge->fresh()->consumed_at
        );
    }

    public function test_expired_activation_credential_is_rejected(): void
    {
        [$school, $role] = $this->schoolFixture();

        $temporaryPassword = 'TemporaryExpiredActivation123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $temporaryPassword
        );

        [$challenge, $activationToken] = $this->activationChallenge(
            $user,
            $school,
            [
                'expires_at' => now()->subMinute(),
            ]
        );

        $this
            ->postJson(
                '/api/auth/first-login/activate',
                [
                    'challenge_id' => $challenge->id,
                    'activation_token' => $activationToken,
                    'password' => 'PermanentExpired123!',
                    'password_confirmation' => 'PermanentExpired123!',
                ]
            )
            ->assertUnauthorized();

        $fresh = $user->fresh();

        $this->assertTrue(
            (bool) $fresh->first_login
        );

        $this->assertTrue(
            Hash::check(
                $temporaryPassword,
                $fresh->password_hash
            )
        );

        $this->assertNull(
            $challenge->fresh()->consumed_at
        );
    }

    public function test_wrong_activation_token_is_rejected_without_consuming_challenge(): void
    {
        [$school, $role] = $this->schoolFixture();

        $user = $this->schoolAdmin(
            $school,
            $role,
            'TemporaryWrongToken123!'
        );

        [$challenge] = $this->activationChallenge(
            $user,
            $school
        );

        $this
            ->postJson(
                '/api/auth/first-login/activate',
                [
                    'challenge_id' => $challenge->id,
                    'activation_token' => Str::random(64),
                    'password' => 'PermanentWrongToken123!',
                    'password_confirmation' => 'PermanentWrongToken123!',
                ]
            )
            ->assertUnauthorized();

        $this->assertNull(
            $challenge->fresh()->consumed_at
        );

        $this->assertTrue(
            (bool) $user->fresh()->first_login
        );
    }

    public function test_activation_challenge_cannot_be_substituted_across_schools(): void
    {
        [$school, $role] = $this->schoolFixture();

        [$otherSchool] = $this->schoolFixture();

        $temporaryPassword = 'TemporaryCrossSchool123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $temporaryPassword
        );

        [$challenge, $activationToken] = $this->activationChallenge(
            $user,
            $otherSchool
        );

        $this
            ->postJson(
                '/api/auth/first-login/activate',
                [
                    'challenge_id' => $challenge->id,
                    'activation_token' => $activationToken,
                    'password' => 'PermanentCrossSchool123!',
                    'password_confirmation' => 'PermanentCrossSchool123!',
                ]
            )
            ->assertUnauthorized();

        $fresh = $user->fresh();

        $this->assertTrue(
            (bool) $fresh->first_login
        );

        $this->assertTrue(
            Hash::check(
                $temporaryPassword,
                $fresh->password_hash
            )
        );

        $this->assertNull(
            $challenge->fresh()->consumed_at
        );
    }

    public function test_temporary_password_cannot_be_reused_as_permanent_password(): void
    {
        [$school, $role] = $this->schoolFixture();

        $temporaryPassword = 'TemporaryReuse123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $temporaryPassword
        );

        [$challenge, $activationToken] = $this->activationChallenge(
            $user,
            $school
        );

        $this
            ->postJson(
                '/api/auth/first-login/activate',
                [
                    'challenge_id' => $challenge->id,
                    'activation_token' => $activationToken,
                    'password' => $temporaryPassword,
                    'password_confirmation' => $temporaryPassword,
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'password',
            ]);

        $fresh = $user->fresh();

        $this->assertTrue(
            (bool) $fresh->first_login
        );

        $this->assertTrue(
            (bool) $fresh->temporary_password
        );

        $this->assertTrue(
            Hash::check(
                $temporaryPassword,
                $fresh->password_hash
            )
        );

        $this->assertNull(
            $challenge->fresh()->consumed_at
        );
    }

    public function test_first_login_sends_activation_otp_without_exposing_secret(): void
    {
        Mail::fake();

        [$school, $role] = $this->schoolFixture();

        $password = 'TemporaryMail123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $password
        );

        $response = $this->postJson(
            '/api/auth/login',
            [
                'username' => $user->username,
                'password' => $password,
            ]
        );

        $response
            ->assertStatus(202)
            ->assertJsonMissingPath('otp')
            ->assertJsonMissingPath('data.otp');

        Mail::assertSent(
            SchoolAdminActivationOtpMail::class,
            function ($mail) use ($user) {
                return $mail->hasTo(
                    $user->email
                );
            }
        );

        Mail::assertSentCount(1);
    }

    public function test_activation_otp_is_hashed_at_rest_and_never_exposed_by_api(): void
    {
        Mail::fake();

        [$school, $role] = $this->schoolFixture();

        $password = 'TemporarySecretHandling123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $password
        );

        $response = $this->postJson(
            '/api/auth/login',
            [
                'username' => $user->username,
                'password' => $password,
            ]
        );

        $response->assertStatus(202);

        $challengeId = $response->json(
            'data.challenge_id'
        );

        $challenge = AuthenticationChallenge::query()
            ->whereKey(
                $challengeId
            )
            ->firstOrFail();

        $capturedOtp = null;

        Mail::assertSent(
            SchoolAdminActivationOtpMail::class,
            function ($mail) use (
                $user,
                &$capturedOtp
            ) {
                $capturedOtp = $mail->otp;

                return $mail->hasTo(
                    $user->email
                );
            }
        );

        $this->assertNotNull(
            $capturedOtp
        );

        $this->assertMatchesRegularExpression(
            '/^\d{6}$/',
            $capturedOtp
        );

        $this->assertTrue(
            Hash::check(
                $capturedOtp,
                $challenge->otp_hash
            )
        );

        $this->assertNotSame(
            $capturedOtp,
            $challenge->otp_hash
        );

        $payload = $response->getContent();

        $this->assertStringNotContainsString(
            $capturedOtp,
            $payload
        );

        $stored = json_encode(
            $challenge->getAttributes(),
            JSON_THROW_ON_ERROR
        );

        $this->assertStringNotContainsString(
            $capturedOtp,
            $stored
        );
    }

    public function test_wrong_otp_increments_failed_attempts_and_exhausts_challenge(): void
    {
        [$school, $role] = $this->schoolFixture();

        $user = $this->schoolAdmin(
            $school,
            $role,
            'TemporaryWrongOtp123!'
        );

        $otp = '482731';
        $challengeToken = Str::random(64);

        $challenge = AuthenticationChallenge::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'school_id' => $school->id,
            ...app(AuthenticationCredentialBindingService::class)->attributesFor($user->fresh()),
            'otp_hash' => Hash::make($otp),
            'purpose' => 'first_login',
            'failed_attempts' => 0,
            'resend_count' => 0,
            'last_sent_at' => now(),
            'expires_at' => now()->addMinutes(10),
            'consumed_at' => null,
            'challenge_nonce_hash' => hash_hmac(
                'sha256',
                $challengeToken,
                (string) config('app.key')
            ),
            'ip_hash' => hash_hmac(
                'sha256',
                '127.0.0.1',
                (string) config('app.key')
            ),
            'user_agent_hash' => null,
        ]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this
                ->postJson(
                    '/api/auth/first-login/verify-otp',
                    [
                        'challenge_id' => $challenge->id,
                        'challenge_token' => $challengeToken,
                        'otp' => '111111',
                    ]
                )
                ->assertUnauthorized();

            $fresh = $challenge->fresh();

            $this->assertSame(
                $attempt,
                (int) $fresh->failed_attempts
            );
        }

        $this->assertNotNull(
            $challenge->fresh()->consumed_at
        );

        $this
            ->postJson(
                '/api/auth/first-login/verify-otp',
                [
                    'challenge_id' => $challenge->id,
                    'challenge_token' => $challengeToken,
                    'otp' => $otp,
                ]
            )
            ->assertUnauthorized();
    }

    public function test_weak_permanent_password_is_rejected_without_consuming_activation_challenge(): void
    {
        [$school, $role] = $this->schoolFixture();

        $temporaryPassword = 'TemporaryWeakPassword123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $temporaryPassword
        );

        [$challenge, $activationToken] = $this->activationChallenge(
            $user,
            $school
        );

        $this
            ->postJson(
                '/api/auth/first-login/activate',
                [
                    'challenge_id' => $challenge->id,
                    'activation_token' => $activationToken,
                    'password' => 'weakpassword',
                    'password_confirmation' => 'weakpassword',
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'password',
            ]);

        $fresh = $user->fresh();

        $this->assertTrue(
            (bool) $fresh->first_login
        );

        $this->assertTrue(
            (bool) $fresh->temporary_password
        );

        $this->assertTrue(
            Hash::check(
                $temporaryPassword,
                $fresh->password_hash
            )
        );

        $this->assertNull(
            $challenge->fresh()->consumed_at
        );
    }

    public function test_second_temporary_login_does_not_destroy_verified_activation_credential(): void
    {
        Mail::fake();

        [$school, $role] = $this->schoolFixture();

        $temporaryPassword = 'TemporaryPreserveActivation123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $temporaryPassword
        );

        [$activationChallenge, $activationToken] = $this->activationChallenge(
            $user,
            $school
        );

        /*
         * A second correct temporary-password login may start another
         * first-login challenge, but it must never revoke an activation
         * credential that already passed OTP verification.
         */
        $this
            ->postJson(
                '/api/auth/login',
                [
                    'username' => $user->username,
                    'password' => $temporaryPassword,
                ]
            )
            ->assertStatus(202)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        $this->assertNull(
            $activationChallenge->fresh()->consumed_at,
            'A verified activation credential must survive another temporary-password login.'
        );

        $newPassword = 'PermanentPreserved123!';

        $this
            ->postJson(
                '/api/auth/first-login/activate',
                [
                    'challenge_id' => $activationChallenge->id,
                    'activation_token' => $activationToken,
                    'password' => $newPassword,
                    'password_confirmation' => $newPassword,
                ]
            )
            ->assertOk()
            ->assertJsonPath(
                'data.authenticated',
                true
            );

        $freshUser = $user->fresh();

        $this->assertFalse(
            (bool) $freshUser->first_login
        );

        $this->assertTrue(
            Hash::check(
                $newPassword,
                $freshUser->password_hash
            )
        );
    }

    public function test_activation_mail_failure_returns_controlled_response_and_leaves_no_usable_challenge(): void
    {
        [$school, $role] = $this->schoolFixture();

        $temporaryPassword = 'TemporaryMailFailure123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $temporaryPassword
        );

        Mail::shouldReceive('to')
            ->once()
            ->andThrow(
                new \RuntimeException(
                    'Simulated SMTP transport failure.'
                )
            );

        $response = $this->postJson(
            '/api/auth/login',
            [
                'username' => $user->username,
                'password' => $temporaryPassword,
            ]
        );

        $response
            ->assertServiceUnavailable()
            ->assertJsonPath(
                'success',
                false
            )
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('otp')
            ->assertJsonMissingPath('data.otp');

        $challenge = AuthenticationChallenge::query()
            ->where(
                'user_id',
                $user->id
            )
            ->where(
                'school_id',
                $school->id
            )
            ->where(
                'purpose',
                'first_login'
            )
            ->latest('created_at')
            ->first();

        $this->assertNotNull(
            $challenge
        );

        $this->assertNotNull(
            $challenge->consumed_at,
            'A challenge whose OTP could not be delivered must be unusable.'
        );

        $this->assertFalse(
            str_contains(
                $response->getContent(),
                'Simulated SMTP transport failure'
            ),
            'Transport exception details must never be exposed.'
        );
    }

    public function test_expired_temporary_password_is_rejected(): void
    {
        [$school, $role] = $this->schoolFixture();

        $password = 'ExpiredTemporary123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $password,
            [
                'temporary_password_expires_at' => now()->subMinute(),
            ]
        );

        $this
            ->postJson(
                '/api/auth/login',
                [
                    'username' => $user->username,
                    'password' => $password,
                ]
            )
            ->assertUnauthorized()
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');
    }

    public function test_normal_activated_school_user_still_receives_jwt(): void
    {
        [$school, $role] = $this->schoolFixture();

        $password = 'PermanentPassword123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $password,
            [
                'first_login' => false,
                'temporary_password' => false,
                'temporary_password_expires_at' => null,
                'force_password_reset_at' => null,
                'activated_at' => now(),
                'email_verified_at' => now(),
            ]
        );

        $this
            ->postJson(
                '/api/auth/login',
                [
                    'username' => $user->username,
                    'password' => $password,
                ]
            )
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'token',
                'data' => [
                    'token',
                ],
            ]);
    }

    public function test_first_login_school_admin_activation_response_does_not_expose_jwt(): void
    {
        [$school, $role] = $this->schoolFixture();

        $password = 'TemporaryActivation123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $password
        );

        $response = $this->postJson(
            '/api/auth/login',
            [
                'username' => $user->username,
                'password' => $password,
            ]
        );

        $response
            ->assertStatus(202)
            ->assertJsonPath(
                'data.authenticated',
                false
            )
            ->assertJsonPath(
                'data.activation_required',
                true
            )
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');
    }

    public function test_first_login_activation_does_not_clear_reset_state_during_login(): void
    {
        [$school, $role] = $this->schoolFixture();

        $password = 'TemporaryState123!';

        $user = $this->schoolAdmin(
            $school,
            $role,
            $password
        );

        $this->postJson(
            '/api/auth/login',
            [
                'username' => $user->username,
                'password' => $password,
            ]
        );

        $fresh = $user->fresh();

        $this->assertTrue(
            (bool) $fresh->first_login
        );

        $this->assertTrue(
            (bool) $fresh->temporary_password
        );

        $this->assertNotNull(
            $fresh->force_password_reset_at
        );

        $this->assertNull(
            $fresh->activated_at
        );
    }

    private function activationChallenge(
        User $user,
        School $school,
        array $overrides = []
    ): array {
        $activationToken = Str::random(64);

        $challenge = AuthenticationChallenge::create(
            array_merge(
                [
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'school_id' => $school->id,
                    ...app(AuthenticationCredentialBindingService::class)->attributesFor($user->fresh()),
                    'otp_hash' => Hash::make(
                        Str::random(64)
                    ),
                    'purpose' => 'activation',
                    'failed_attempts' => 0,
                    'resend_count' => 0,
                    'last_sent_at' => now(),
                    'expires_at' => now()->addMinutes(10),
                    'consumed_at' => null,
                    'challenge_nonce_hash' => hash_hmac(
                        'sha256',
                        $activationToken,
                        (string) config('app.key')
                    ),
                    'ip_hash' => hash_hmac(
                        'sha256',
                        '127.0.0.1',
                        (string) config('app.key')
                    ),
                    'user_agent_hash' => null,
                ],
                $overrides
            )
        );

        return [
            $challenge,
            $activationToken,
        ];
    }

    private function schoolFixture(): array
    {
        $school = School::create([
            'id' => (string) Str::uuid(),
            'school_name' => 'Activation Test '.Str::upper(Str::random(4)),
            'school_code' => 'ATS'.Str::upper(Str::random(8)),
            'login_prefix' => 'ATS',
            'active' => true,
            'is_deleted' => false,
            'lifecycle_state' => 'active',
            'lifecycle_version' => 1,
            'timezone' => 'Africa/Nairobi',
            'locale' => 'en',
        ]);

        $role = Role::query()
            ->where(
                'role_name',
                'School Admin'
            )
            ->whereNull('school_id')
            ->where(
                'system_role',
                true
            )
            ->where(
                'active',
                true
            )
            ->firstOrFail();

        return [$school, $role];
    }

    private function schoolAdmin(
        School $school,
        Role $role,
        string $password,
        array $overrides = []
    ): User {
        return User::create(
            array_merge(
                [
                    'id' => (string) Str::uuid(),
                    'school_id' => $school->id,
                    'role_id' => $role->id,
                    'username' => 'school.admin.'.Str::lower(Str::random(8)),
                    'password_hash' => Hash::make($password),
                    'email' => 'school-admin-'.Str::lower(Str::random(8)).'@example.test',
                    'first_name' => 'School',
                    'last_name' => 'Administrator',
                    'active' => true,
                    'is_deleted' => false,
                    'first_login' => true,
                    'temporary_password' => true,
                    'temporary_password_expires_at' => now()->addHours(24),
                    'force_password_reset_at' => now(),
                    'activated_at' => null,
                    'email_verified_at' => null,
                    'auth_generation' => 1,
                ],
                $overrides
            )
        );
    }
}

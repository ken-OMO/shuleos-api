<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuthenticationChallenge;
use App\Models\School;
use App\Models\User;
use App\Services\Auth\AuthenticationCredentialBindingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthenticationCredentialBindingPersistenceTest extends TestCase
{
    use DatabaseTransactions;

    private AuthenticationCredentialBindingService $binding;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame(
            'shuleos_assessment_fk_test',
            DB::connection()->getDatabaseName()
        );

        $this->assertSame(
            'shuleos_assessment_fk_test',
            DB::selectOne('select current_database() as name')->name
        );

        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        ]);

        $this->binding = app(AuthenticationCredentialBindingService::class);
    }

    public function test_platform_binding_survives_database_round_trip(): void
    {
        $this->assertRoundTrip($this->user(false));
    }

    public function test_school_binding_survives_database_round_trip(): void
    {
        $this->assertRoundTrip($this->user(true));
    }

    public function test_security_timestamp_precision_survives_persistence(): void
    {
        $user = $this->user(true);

        $timestamp = now()->setMicrosecond(123456);

        $user->forceFill([
            'temporary_password_expires_at' => $timestamp->copy()->addHour(),
            'force_password_reset_at' => $timestamp->copy(),
            'suspended_at' => $timestamp->copy(),
        ]);

        $expected = $this->binding->fingerprint($user);

        $user->save();

        $current = $user->fresh();

        $this->assertSame(
            $timestamp->getTimestamp(),
            $current->force_password_reset_at->getTimestamp()
        );

        $this->assertSame(
            $timestamp->getTimestamp(),
            $current->suspended_at->getTimestamp()
        );

        $this->assertSame(
            $timestamp->copy()->addHour()->getTimestamp(),
            $current->temporary_password_expires_at->getTimestamp()
        );

        $this->assertSame(
            $expected,
            $this->binding->fingerprint($current)
        );

        $this->assertRoundTrip($current);
    }

    public function test_persisted_password_change_invalidates_binding(): void
    {
        $this->assertMutationRejected('password_hash', Hash::make('Rotated#Binding99'));
    }

    public function test_persisted_generation_change_invalidates_binding(): void
    {
        $this->assertMutationRejected('auth_generation', 8);
    }

    public function test_persisted_email_change_invalidates_binding(): void
    {
        $this->assertMutationRejected(
            'email',
            'rotated-'.Str::uuid().'@example.test'
        );
    }

    public function test_persisted_invitation_generation_change_invalidates_binding(): void
    {
        $this->assertMutationRejected('invitation_generation', 4);
    }

    public function test_correctly_formatted_tampered_fingerprint_is_rejected(): void
    {
        $user = $this->user(false);
        $challenge = $this->challenge($user);

        $original = $challenge->credential_fingerprint;

        $tampered = ($original[0] === 'a' ? 'b' : 'a').substr($original, 1);

        $this->assertNotSame($original, $tampered);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $tampered);

        $this->assertSame(
            1,
            DB::table('authentication_challenges')
                ->where('id', $challenge->id)
                ->update(['credential_fingerprint' => $tampered])
        );

        $current = $challenge->fresh();

        $this->assertSame($tampered, $current->credential_fingerprint);

        $this->assertFalse(
            $this->binding->matches($current, $user->fresh())
        );
    }

    public function test_persisted_legacy_unbound_challenge_is_rejected(): void
    {
        $user = $this->user(true);

        $challenge = $this->challenge($user, false)->fresh();

        $this->assertNull($challenge->auth_generation);
        $this->assertNull($challenge->credential_fingerprint);

        $this->assertFalse(
            $this->binding->matches($challenge, $user->fresh())
        );
    }

    public function test_persisted_binding_attributes_are_hidden_from_serialization(): void
    {
        $user = $this->user(false);

        $challenge = $this->challenge($user)->fresh();

        $this->assertNotNull($challenge->auth_generation);
        $this->assertNotNull($challenge->credential_fingerprint);

        $this->assertArrayNotHasKey('auth_generation', $challenge->toArray());
        $this->assertArrayNotHasKey('credential_fingerprint', $challenge->toArray());

        $serialized = json_decode(
            $challenge->toJson(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertArrayNotHasKey('auth_generation', $serialized);
        $this->assertArrayNotHasKey('credential_fingerprint', $serialized);

        $this->assertStringNotContainsString(
            $challenge->credential_fingerprint,
            $challenge->toJson()
        );
    }

    public function test_persisted_ordinary_activity_preserves_binding(): void
    {
        $user = $this->user(true);
        $challenge = $this->challenge($user);

        $this->assertSame(
            1,
            DB::table('users')
                ->where('id', $user->id)
                ->update([
                    'failed_login_attempts' => 2,
                    'last_failed_login' => now(),
                    'last_login' => now(),
                    'email_verified_at' => now(),
                    'updated_at' => now(),
                ])
        );

        $current = $user->fresh();

        $this->assertSame(2, (int) $current->failed_login_attempts);
        $this->assertNotNull($current->email_verified_at);

        $this->assertTrue(
            $this->binding->matches($challenge->fresh(), $current)
        );

        $this->assertTrue(
            $this->binding->matchesSnapshot($current, $user)
        );
    }

    public function test_database_generated_defaults_are_loaded_before_binding(): void
    {
        $user = $this->user(false, false);

        $this->assertSame(1, $user->auth_generation);
        $this->assertSame(1, $user->invitation_generation);
        $this->assertFalse($user->requires_school_code);
        $this->assertFalse($user->mfa_enabled);
        $this->assertFalse($user->is_deleted);

        $this->assertRoundTrip($user);
    }

    private function assertRoundTrip(User $user): void
    {
        $attributes = $this->binding->attributesFor($user);

        $challenge = $this->challenge($user);

        $stored = DB::table('authentication_challenges')
            ->where('id', $challenge->id)
            ->first();

        $this->assertNotNull($stored);

        $this->assertSame(
            $attributes['auth_generation'],
            (int) $stored->auth_generation
        );

        $this->assertSame(
            $attributes['credential_fingerprint'],
            $stored->credential_fingerprint
        );

        $currentChallenge = $challenge->fresh();
        $currentUser = $user->fresh();

        $this->assertNotNull($currentChallenge);
        $this->assertNotNull($currentUser);

        $this->assertSame(
            $attributes['auth_generation'],
            $currentChallenge->auth_generation
        );

        $this->assertSame(
            $attributes['credential_fingerprint'],
            $currentChallenge->credential_fingerprint
        );

        $this->assertSame(
            $currentUser->school_id,
            $currentChallenge->school_id
        );

        $this->assertTrue(
            $this->binding->matches($currentChallenge, $currentUser)
        );

        $this->assertTrue(
            $this->binding->matchesSnapshot($currentUser, $user)
        );
    }

    private function assertMutationRejected(string $column, mixed $value): void
    {
        $user = $this->user(true);
        $challenge = $this->challenge($user);

        $this->assertTrue($this->binding->matches($challenge, $user));

        $this->assertNotSame($user->getAttribute($column), $value);

        $this->assertSame(
            1,
            DB::table('users')
                ->where('id', $user->id)
                ->update([$column => $value])
        );

        $current = $user->fresh();

        $this->assertSame($value, $current->getAttribute($column));

        $this->assertFalse(
            $this->binding->matches($challenge->fresh(), $current)
        );

        $this->assertFalse(
            $this->binding->matchesSnapshot($current, $user)
        );

        $this->assertTrue(
            $this->binding->matches($challenge->fresh(), $user)
        );
    }

    private function challenge(
        User $user,
        bool $bound = true
    ): AuthenticationChallenge {
        return AuthenticationChallenge::create(array_merge([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'school_id' => $user->school_id,
            'otp_hash' => Hash::make('482731'),
            'purpose' => 'first_login',
            'failed_attempts' => 0,
            'resend_count' => 0,
            'last_sent_at' => now(),
            'expires_at' => now()->addMinutes(10),
            'consumed_at' => null,
            'challenge_nonce_hash' => hash('sha256', Str::random(64)),
            'ip_hash' => null,
            'user_agent_hash' => null,
        ], $bound ? $this->binding->attributesFor($user) : []));
    }

    private function user(
        bool $schoolScoped,
        bool $explicitGenerations = true
    ): User {
        $school = null;

        if ($schoolScoped) {
            $school = School::create([
                'id' => (string) Str::uuid(),
                'school_name' => 'Credential Binding Persistence Test',
                'school_code' => 'CBP'.Str::upper(Str::random(8)),
                'login_prefix' => 'CBP',
                'active' => true,
                'is_deleted' => false,
                'lifecycle_state' => 'active',
                'lifecycle_version' => 1,
                'timezone' => 'Africa/Nairobi',
                'locale' => 'en',
            ]);
        }

        $roleId = DB::table('roles')
            ->where('role_name', $schoolScoped ? 'School Admin' : 'Platform Owner')
            ->whereNull('school_id')
            ->where('system_role', true)
            ->where('active', true)
            ->value('id');

        $this->assertNotNull($roleId);

        $attributes = [
            'id' => (string) Str::uuid(),
            'school_id' => $school?->id,
            'role_id' => $roleId,
            'username' => 'binding-'.Str::uuid(),
            'password_hash' => Hash::make('Temporary#Binding99'),
            'email' => 'binding-'.Str::uuid().'@example.test',
            'first_name' => 'Credential',
            'last_name' => 'Persistence',
            'active' => true,
            'first_login' => true,
            'temporary_password' => true,
            'temporary_password_expires_at' => now()->addHour(),
            'force_password_reset_at' => now(),
        ];

        if ($explicitGenerations) {
            $attributes['auth_generation'] = 7;
            $attributes['invitation_generation'] = 3;
        }

        return User::create($attributes)->fresh();
    }
}

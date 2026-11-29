<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\AuthenticationChallenge;
use App\Models\User;
use App\Services\Auth\AuthenticationCredentialBindingService;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthenticationCredentialBindingServiceTest extends TestCase
{
    private AuthenticationCredentialBindingService $binding;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'app.previous_keys' => [],
        ]);

        $this->binding = new AuthenticationCredentialBindingService;
    }

    public function test_valid_platform_binding_matches(): void
    {
        $user = $this->user([
            'school_id' => null,
        ]);

        $this->assertValidBinding($user);
    }

    public function test_valid_school_binding_matches(): void
    {
        $this->assertValidBinding($this->user());
    }

    #[DataProvider('credentialChanges')]
    public function test_security_sensitive_change_invalidates_binding(
        string $attribute,
        mixed $value
    ): void {
        $original = $this->user();
        $challenge = $this->challenge($original);

        $current = clone $original;

        $current->forceFill([
            $attribute => $value,
        ]);

        $this->assertNotSame(
            $original->getAttribute($attribute),
            $current->getAttribute($attribute)
        );

        $this->assertNotSame(
            $this->binding->fingerprint($original),
            $this->binding->fingerprint($current)
        );

        $this->assertFalse(
            $this->binding->matches($challenge, $current)
        );

        $this->assertFalse(
            $this->binding->matchesSnapshot($current, $original)
        );

        $this->assertTrue(
            $this->binding->matches($challenge, $original)
        );
    }

    public static function credentialChanges(): array
    {
        return [
            'user identity' => ['id', 'user-2'],
            'school identity' => ['school_id', 'school-2'],
            'primary role' => ['role_id', 'role-2'],
            'password hash' => ['password_hash', 'synthetic-hash-2'],
            'email' => ['email', 'changed@example.test'],
            'authentication generation' => ['auth_generation', 2],
            'invitation generation' => ['invitation_generation', 2],
            'school code requirement' => ['requires_school_code', false],
            'first login' => ['first_login', false],
            'temporary password' => ['temporary_password', false],
            'temporary password expiry' => [
                'temporary_password_expires_at',
                '2030-01-02 12:00:00',
            ],
            'forced reset' => [
                'force_password_reset_at',
                '2030-01-01 10:00:00',
            ],
            'active status' => ['active', false],
            'deleted status' => ['is_deleted', true],
            'suspension' => ['suspended_at', '2030-01-01 11:00:00'],
            'mfa status' => ['mfa_enabled', false],
        ];
    }

    public function test_ordinary_activity_does_not_change_binding(): void
    {
        $original = $this->user();
        $challenge = $this->challenge($original);

        $current = clone $original;

        $current->forceFill([
            'failed_login_attempts' => 4,
            'last_failed_login' => '2030-01-01 10:00:00',
            'last_login' => '2030-01-01 10:01:00',
            'email_verified_at' => '2030-01-01 10:02:00',
            'updated_at' => '2030-01-01 10:03:00',
        ]);

        $this->assertSame(
            $this->binding->fingerprint($original),
            $this->binding->fingerprint($current)
        );

        $this->assertTrue(
            $this->binding->matches($challenge, $current)
        );

        $this->assertTrue(
            $this->binding->matchesSnapshot($current, $original)
        );
    }

    #[DataProvider('invalidChallengeBindings')]
    public function test_invalid_challenge_binding_is_rejected(
        array $changes
    ): void {
        $user = $this->user();

        $challenge = $this->challenge($user);

        $challenge->forceFill($changes);

        $this->assertFalse(
            $this->binding->matches($challenge, $user)
        );
    }

    public static function invalidChallengeBindings(): array
    {
        return [
            'legacy unbound' => [[
                'auth_generation' => null,
                'credential_fingerprint' => null,
            ]],
            'missing generation' => [[
                'auth_generation' => null,
            ]],
            'missing fingerprint' => [[
                'credential_fingerprint' => null,
            ]],
            'zero generation' => [[
                'auth_generation' => 0,
            ]],
            'different generation' => [[
                'auth_generation' => 2,
            ]],
            'short fingerprint' => [[
                'credential_fingerprint' => str_repeat('a', 63),
            ]],
            'non hexadecimal fingerprint' => [[
                'credential_fingerprint' => str_repeat('z', 64),
            ]],
            'wrong challenge user' => [[
                'user_id' => 'user-2',
            ]],
            'wrong challenge school' => [[
                'school_id' => 'school-2',
            ]],
        ];
    }

    #[DataProvider('invalidApplicationKeys')]
    public function test_invalid_application_key_fails_closed(
        mixed $key
    ): void {
        config(['app.key' => $key]);

        $this->expectException(LogicException::class);

        $this->binding->attributesFor($this->user());
    }

    public static function invalidApplicationKeys(): array
    {
        return [
            'missing key' => [null],
            'empty key' => [''],
            'short raw key' => [str_repeat('a', 31)],
            'invalid base64 key' => ['base64:!!!'],
            'wrong decoded length' => [
                'base64:'.base64_encode(str_repeat('a', 16)),
            ],
        ];
    }

    public function test_rotated_key_rejects_previous_binding(): void
    {
        $user = $this->user();

        $challenge = $this->challenge($user);

        $previousKey = config('app.key');

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'app.previous_keys' => [$previousKey],
        ]);

        $this->assertFalse(
            $this->binding->matches($challenge, $user)
        );

        $this->assertTrue(
            $this->binding->matches(
                $this->challenge($user),
                $user
            )
        );
    }

    public function test_raw_and_base64_keys_are_equivalent(): void
    {
        $user = $this->user();

        $encodedFingerprint = $this->binding->fingerprint($user);

        config([
            'app.key' => str_repeat('a', 32),
        ]);

        $this->assertSame(
            $encodedFingerprint,
            $this->binding->fingerprint($user)
        );
    }

    #[DataProvider('invalidUserSnapshots')]
    public function test_invalid_user_snapshot_fails_closed(
        array $changes
    ): void {
        $this->expectException(LogicException::class);

        $this->binding->attributesFor(
            $this->user($changes)
        );
    }

    public static function invalidUserSnapshots(): array
    {
        return [
            'missing identity' => [['id' => null]],
            'empty identity' => [['id' => '']],
            'missing password hash' => [['password_hash' => null]],
            'missing generation' => [['auth_generation' => null]],
            'zero generation' => [['auth_generation' => 0]],
        ];
    }

    public function test_binding_attributes_are_hidden_from_serialization(): void
    {
        $user = $this->user();

        $challenge = $this->challenge($user);

        $this->assertSame(1, $challenge->auth_generation);

        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f]{64}\z/',
            $challenge->credential_fingerprint
        );

        $serialized = $challenge->toArray();

        $this->assertArrayNotHasKey(
            'auth_generation',
            $serialized
        );

        $this->assertArrayNotHasKey(
            'credential_fingerprint',
            $serialized
        );

        $this->assertStringNotContainsString(
            $challenge->credential_fingerprint,
            $challenge->toJson()
        );

        $this->assertSame(
            $user->getKey(),
            $serialized['user_id']
        );
    }

    private function assertValidBinding(User $user): void
    {
        $attributes = $this->binding->attributesFor($user);

        $this->assertSame(
            ['auth_generation', 'credential_fingerprint'],
            array_keys($attributes)
        );

        $this->assertSame(1, $attributes['auth_generation']);

        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f]{64}\z/',
            $attributes['credential_fingerprint']
        );

        $this->assertSame(
            $attributes,
            $this->binding->attributesFor(clone $user)
        );

        $this->assertTrue(
            $this->binding->matches(
                $this->challenge($user),
                $user
            )
        );

        $this->assertTrue(
            $this->binding->matchesSnapshot(clone $user, $user)
        );
    }

    private function user(array $overrides = []): User
    {
        $user = new User;

        $user->forceFill(array_replace([
            'id' => 'user-1',
            'school_id' => 'school-1',
            'role_id' => 'role-1',
            'password_hash' => 'synthetic-hash-1',
            'email' => 'original@example.test',
            'auth_generation' => 1,
            'invitation_generation' => 1,
            'requires_school_code' => true,
            'first_login' => true,
            'temporary_password' => true,
            'temporary_password_expires_at' => '2030-01-01 12:00:00',
            'force_password_reset_at' => null,
            'active' => true,
            'is_deleted' => false,
            'suspended_at' => null,
            'mfa_enabled' => true,
            'email_verified_at' => null,
            'failed_login_attempts' => 0,
            'last_failed_login' => null,
            'last_login' => null,
        ], $overrides));

        return $user;
    }

    private function challenge(User $user): AuthenticationChallenge
    {
        return new AuthenticationChallenge(array_merge([
            'id' => 'challenge-1',
            'user_id' => $user->getKey(),
            'school_id' => $user->school_id,
            'purpose' => 'first_login',
        ], $this->binding->attributesFor($user)));
    }
}

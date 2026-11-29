<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\AccountLockoutService;
use App\Services\Auth\AuthContextService;
use App\Services\Auth\AuthenticationAuditService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\SchoolBusinessTestDatabase;
use Tests\TestCase;

class AuthenticationContractTest extends TestCase
{
    use DatabaseTransactions;

    private array $ids = [];

    protected function setUpTraits()
    {
        SchoolBusinessTestDatabase::assertIsolated();

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jwt.secret' => str_repeat('authentication-contract-test-secret-', 3),
            'jwt.ttl' => 60,
            'jwt.blacklist_enabled' => true,
        ]);
        foreach (['school', 'other_school', 'user', 'primary_role', 'additional_role', 'other_role'] as $key) {
            $this->ids[$key] = (string) Str::uuid();
        }

        DB::table('schools')->insert([
            [
                'id' => $this->ids['school'], 'school_name' => 'Contract School', 'school_code' => 'AUTH-1',
                'short_name' => 'Contract', 'active' => true, 'is_deleted' => false, 'lifecycle_state' => 'active',
                'timezone' => 'Africa/Nairobi', 'locale' => 'en', 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => $this->ids['other_school'], 'school_name' => 'Unrelated School', 'school_code' => 'AUTH-2',
                'short_name' => null, 'active' => true, 'is_deleted' => false, 'lifecycle_state' => 'active',
                'timezone' => 'Africa/Nairobi', 'locale' => 'en', 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);
        $teacherRoleId = DB::table('roles')
            ->where('role_name', 'Teacher')
            ->value('id');

        if (! $teacherRoleId) {
            throw new \RuntimeException('Required migrated Teacher role was not found.');
        }

        $this->ids['primary_role'] = $teacherRoleId;

        DB::table('roles')->insert([
            ['id' => $this->ids['additional_role'], 'role_name' => 'Academic Reviewer', 'school_id' => $this->ids['school'], 'active' => true, 'created_at' => now()],
            ['id' => $this->ids['other_role'], 'role_name' => 'Other School Administrator', 'school_id' => $this->ids['other_school'], 'active' => true, 'created_at' => now()],
        ]);
        User::create([
            'id' => $this->ids['user'], 'school_id' => $this->ids['school'], 'role_id' => $this->ids['primary_role'],
            'username' => 'contract-user', 'password_hash' => Hash::make('correct-password'), 'email' => 'contract@example.test',
            'first_name' => 'Contract', 'last_name' => 'User', 'active' => true, 'first_login' => false,
            'auth_generation' => 1, 'is_deleted' => false,
        ]);
        DB::table('user_roles')->insert([
            ['user_id' => $this->ids['user'], 'role_id' => $this->ids['additional_role']],
            ['user_id' => $this->ids['user'], 'role_id' => $this->ids['other_role']],
        ]);
        $this->grant('primary_role', ['view_dashboard', 'shared_permission']);
        $this->grant('additional_role', ['approve_lesson_plans', 'shared_permission']);
        $this->grant('other_role', ['manage_other_school']);
    }

    public function test_valid_login_returns_compatible_token_and_safe_authoritative_context(): void
    {
        $response = $this->login();

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('token_type', 'bearer')
            ->assertJsonPath('expires_in', 3600)
            ->assertJsonPath('data.token_type', 'bearer')
            ->assertJsonPath('data.expires_in', 3600)
            ->assertJsonPath('data.user.school.id', $this->ids['school'])
            ->assertJsonPath('data.user.school.name', 'Contract School')
            ->assertJsonPath('data.user.roles', ['Academic Reviewer', 'Teacher'])
            ->assertJsonPath('data.user.permissions', [
                'access_teacher_portal',
                'approve_lesson_plans',
                'shared_permission',
                'submit_teacher_duty_reports',
                'view_dashboard',
                'view_own_teacher_assignments',
                'view_teacher_analytics',
                'view_teacher_classes',
                'view_teacher_dashboard',
                'view_teacher_learners',
            ])
            ->assertJsonMissingPath('data.user.role_id')
            ->assertJsonMissingPath('data.user.password_hash')
            ->assertJsonMissingPath('data.user.password_reset_token')
            ->assertJsonMissingPath('data.user.manage_other_school');

        $this->assertSame($response->json('token'), $response->json('data.token'));
        $this->assertSame($response->json('user'), $response->json('data.user'));
        $this->assertNotEmpty($response->json('token'));
        $this->assertNotContains('Other School Administrator', $response->json('data.user.roles'));
        $this->assertNotContains('manage_other_school', $response->json('data.user.permissions'));
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->ids['user'], 'action' => 'authentication_login_succeeded',
            'old_values' => null, 'new_values' => null,
        ]);
    }

    public function test_auth009_retries_and_success_emit_one_secret_free_event_per_outcome(): void
    {
        $canary = 'auth009-private-'.Str::random(32);
        $this->withHeaders(['User-Agent' => $canary, 'Authorization' => 'Bearer '.$canary]);
        foreach ([1, 2] as $attempt) {
            $this->postJson('/api/auth/login', ['username' => 'contract-user', 'password' => $canary])
                ->assertUnauthorized()->assertJsonMissingPath('data.token');
        }
        $success = $this->login()->assertOk();
        $events = DB::table('audit_logs')->where('module', 'Authentication')
            ->where('school_id', $this->ids['school'])->where('user_id', $this->ids['user'])->get();
        $this->assertEqualsCanonicalizing([
            'authentication_login_failed', 'authentication_login_failed', 'authentication_login_succeeded',
        ], $events->pluck('action')->all());
        $this->assertStringNotContainsString($canary, $events->toJson());
        $this->assertStringNotContainsString($success->json('data.token'), $events->toJson());
        foreach ($events as $event) {
            $this->assertNull($event->old_values);
            $this->assertNull($event->new_values);
            $this->assertNull($event->user_agent);
        }
        $this->assertDatabaseHas('users', ['id' => $this->ids['user'], 'failed_login_attempts' => 0]);
    }

    public function test_auth009_optional_audit_write_failure_preserves_authentication_and_enforcement(): void
    {
        $max = DB::table('information_schema.columns')->where('table_schema', 'public')
            ->where('table_name', 'audit_logs')->where('column_name', 'action')->value('character_maximum_length');
        $this->assertGreaterThan(0, $max);
        $this->app->instance(AuthenticationAuditService::class, new class((int) $max) extends AuthenticationAuditService
        {
            public function __construct(private int $max) {}

            public function record(Request $request, string $action, ?User $user = null): void
            {
                parent::record($request, str_pad($action, $this->max + 1, 'x'), $user);
            }
        });

        $this->postJson('/api/auth/login', ['username' => 'contract-user', 'password' => 'wrong-password'])
            ->assertUnauthorized()->assertJsonMissingPath('data.token');
        $this->assertDatabaseHas('users', ['id' => $this->ids['user'], 'failed_login_attempts' => 1]);
        $this->login()->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('users', ['id' => $this->ids['user'], 'failed_login_attempts' => 0]);
        $this->assertFalse(DB::table('audit_logs')->where('user_id', $this->ids['user'])->exists());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_auth010_audit_outage_retains_redacted_events_without_changing_authentication(bool $missing): void
    {
        Storage::fake('local');
        Log::spy();
        if ($missing) {
            DB::statement('ALTER TABLE public.audit_logs RENAME TO auth010_hidden_audit_logs');
        } else {
            DB::statement("ALTER TABLE public.audit_logs ADD CONSTRAINT auth010_reject_optional_audit CHECK (module <> 'Authentication') NOT VALID");
        }

        $secret = 'auth010-private-'.Str::random(32);
        $this->withHeaders(['User-Agent' => $secret, 'Authorization' => 'Bearer '.$secret])
            ->postJson('/api/auth/login', ['username' => 'contract-user', 'password' => $secret])
            ->assertUnauthorized()->assertJsonMissingPath('data.token');
        $this->assertDatabaseHas('users', ['id' => $this->ids['user'], 'failed_login_attempts' => 1]);
        $token = $this->login()->assertOk()->json('data.token');
        $this->assertIsString($token);
        $this->assertDatabaseHas('users', ['id' => $this->ids['user'], 'failed_login_attempts' => 0]);

        Log::shouldHaveReceived('warning')->twice()->with('authentication_audit_write_unavailable', [
            'reason' => $missing ? 'storage_missing' : 'write_failed', 'retained_for_replay' => true,
        ]);
        $disk = Storage::disk('local');
        $paths = $disk->files('authentication-audit-pending');
        $this->assertCount(2, $paths);
        $actions = [];
        foreach ($paths as $path) {
            $json = $disk->get($path);
            $this->assertStringNotContainsString($secret, $json);
            $this->assertStringNotContainsString($token, $json);
            $event = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['id', 'school_id', 'user_id', 'action', 'created_at'], array_keys($event));
            $this->assertSame($event['id'].'.json', basename($path));
            $this->assertSame($this->ids['school'], $event['school_id']);
            $this->assertSame($this->ids['user'], $event['user_id']);
            $actions[] = $event['action'];
        }
        $this->assertEqualsCanonicalizing(['authentication_login_failed', 'authentication_login_succeeded'], $actions);
    }

    public function test_auth010_recovery_and_logger_failures_do_not_weaken_lockout(): void
    {
        Storage::fake('local')->put('authentication-audit-pending', 'file blocks the directory');
        Log::shouldReceive('warning')->once()->with('authentication_audit_write_unavailable', [
            'reason' => 'write_failed', 'retained_for_replay' => false,
        ])->andThrow(new \RuntimeException('Synthetic logger error'));
        DB::statement("ALTER TABLE public.audit_logs ADD CONSTRAINT auth010_reject_optional_audit CHECK (module <> 'Authentication') NOT VALID");

        $this->postJson('/api/auth/login', ['username' => 'contract-user', 'password' => 'wrong-password'])
            ->assertUnauthorized()->assertJsonMissingPath('data.token');
        $this->assertDatabaseHas('users', ['id' => $this->ids['user'], 'failed_login_attempts' => 1]);
    }

    public function test_me_uses_the_same_safe_resource_contract(): void
    {
        $login = $this->login();
        $me = $this->withToken($login->json('token'))->getJson('/api/auth/me');

        $me->assertOk()->assertJsonPath('data.user.id', $this->ids['user']);
        $this->assertSame($login->json('data.user'), $me->json('data.user'));
        $this->assertSame($me->json('user'), $me->json('data.user'));
    }

    public function test_refresh_returns_new_token_and_recalculates_roles_and_permissions(): void
    {
        $login = $this->login();
        $newRole = (string) Str::uuid();
        DB::table('roles')->insert(['id' => $newRole, 'role_name' => 'Senior Teacher', 'school_id' => null, 'active' => true, 'created_at' => now()]);
        DB::table('user_roles')->insert(['user_id' => $this->ids['user'], 'role_id' => $newRole]);
        $permissionId = $this->permission('view_new_contract_permission');
        DB::table('role_permissions')->insert(['id' => (string) Str::uuid(), 'role_id' => $newRole, 'permission_id' => $permissionId, 'created_at' => now()]);

        $refresh = $this->withToken($login->json('token'))->postJson('/api/auth/refresh');

        $refresh->assertOk()
            ->assertJsonPath('data.user.roles', ['Academic Reviewer', 'Senior Teacher', 'Teacher'])
            ->assertJsonPath('data.user.permissions', [
                'access_teacher_portal',
                'approve_lesson_plans',
                'shared_permission',
                'submit_teacher_duty_reports',
                'view_dashboard',
                'view_new_contract_permission',
                'view_own_teacher_assignments',
                'view_teacher_analytics',
                'view_teacher_classes',
                'view_teacher_dashboard',
                'view_teacher_learners',
            ]);
        $this->assertNotSame($login->json('token'), $refresh->json('data.token'));
        $this->withToken($login->json('token'))->getJson('/api/auth/me')->assertUnauthorized();
        $this->withToken($refresh->json('data.token'))->getJson('/api/auth/me')->assertOk();
    }

    public function test_refresh_preserves_security_claims_and_rotates_token_identity(): void
    {
        $this->freezeSecond();

        DB::table('users')
            ->where('id', $this->ids['user'])
            ->update(['auth_generation' => 7]);

        $login = $this->login();
        $login->assertOk();

        $originalToken = $login->json('token');
        $this->assertIsString($originalToken);
        $this->assertNotEmpty($originalToken);

        $originalClaims = $this->decodeRefreshTestClaims($originalToken);

        $this->assertSame($this->ids['user'], $originalClaims['sub']);
        $this->assertSame($this->ids['school'], $originalClaims['school_id']);
        $this->assertSame($this->ids['primary_role'], $originalClaims['role_id']);
        $this->assertSame('contract-user', $originalClaims['username']);
        $this->assertSame(7, $originalClaims['auth_generation']);
        $this->assertNotEmpty($originalClaims['prv']);
        $this->assertNotEmpty($originalClaims['jti']);

        $this->travel(2)->minutes();

        $refresh = $this->withToken($originalToken)
            ->postJson('/api/auth/refresh');

        $refresh->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $this->ids['user'])
            ->assertJsonPath('data.user.school.id', $this->ids['school']);

        $newToken = $refresh->json('data.token');

        $this->assertIsString($newToken);
        $this->assertNotEmpty($newToken);
        $this->assertNotSame($originalToken, $newToken);
        $this->assertSame($refresh->json('token'), $newToken);

        $newClaims = $this->decodeRefreshTestClaims($newToken);

        foreach ([
            'sub',
            'school_id',
            'role_id',
            'username',
            'auth_generation',
            'prv',
            'iat',
        ] as $claim) {
            $this->assertArrayHasKey($claim, $newClaims);
            $this->assertSame(
                $originalClaims[$claim],
                $newClaims[$claim],
                'Unexpected refreshed claim: '.$claim
            );
        }

        $this->assertArrayHasKey('jti', $newClaims);
        $this->assertNotEmpty($newClaims['jti']);
        $this->assertNotSame($originalClaims['jti'], $newClaims['jti']);

        $this->withToken($originalToken)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->withToken($newToken)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->ids['user']);
    }

    public function test_refresh_rejects_revoked_authentication_generation(): void
    {
        $login = $this->login();
        $login->assertOk();

        $token = $login->json('token');
        $this->assertIsString($token);
        $this->assertNotEmpty($token);

        DB::table('users')
            ->where('id', $this->ids['user'])
            ->increment('auth_generation');

        $this->assertRefreshRejectedWithoutAccountMutation($token);
    }

    public function test_school_forced_reset_blocks_existing_jwt(): void
    {
        $this->assertRestrictedSchoolJwt([
            'force_password_reset_at' => now(),
        ]);
    }

    public function test_school_first_login_blocks_existing_jwt(): void
    {
        $this->assertRestrictedSchoolJwt([
            'first_login' => true,
        ]);
    }

    public function test_school_temporary_password_blocks_existing_jwt(): void
    {
        $this->assertRestrictedSchoolJwt([
            'temporary_password' => true,
            'temporary_password_expires_at' => now()->addHour(),
        ]);
    }

    public function test_restricted_school_account_can_logout(): void
    {
        $token = $this->login()->assertOk()->json('token');

        DB::table('users')
            ->where('id', $this->ids['user'])
            ->update(['force_password_reset_at' => now()]);

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->withToken($token)
            ->postJson('/api/auth/logout')
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'message' => 'Successfully logged out',
            ]);

        DB::table('users')
            ->where('id', $this->ids['user'])
            ->update(['force_password_reset_at' => null]);

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->withToken($token)
            ->postJson('/api/auth/refresh')
            ->assertUnauthorized();
    }

    private function assertRestrictedSchoolJwt(array $changes): void
    {
        $token = $this->login()->assertOk()->json('token');

        $this->assertIsString($token);

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk();

        $this->assertSame(
            1,
            DB::table('users')
                ->where('id', $this->ids['user'])
                ->update($changes)
        );

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertJsonMissingPath('user')
            ->assertJsonMissingPath('data.user');

        $this->assertRefreshRejectedWithoutAccountMutation($token);
    }

    public function test_refresh_rejects_account_requiring_forced_password_reset(): void
    {
        $login = $this->login();
        $login->assertOk();

        $token = $login->json('token');
        $this->assertIsString($token);
        $this->assertNotEmpty($token);

        DB::table('users')
            ->where('id', $this->ids['user'])
            ->update(['force_password_reset_at' => now()]);

        $this->assertRefreshRejectedWithoutAccountMutation($token);
    }

    public function test_refresh_rejects_missing_generation_claim(): void
    {
        $this->assertInvalidRefreshClaimRejected('auth_generation', null, true);
    }

    public function test_refresh_rejects_malformed_generation_claim(): void
    {
        $this->assertInvalidRefreshClaimRejected('auth_generation', '1abc');
    }

    public function test_refresh_rejects_zero_generation_claim(): void
    {
        $this->assertInvalidRefreshClaimRejected('auth_generation', 0);
    }

    public function test_refresh_rejects_negative_generation_claim(): void
    {
        $this->assertInvalidRefreshClaimRejected('auth_generation', -1);
    }

    public function test_refresh_rejects_numeric_string_generation_claim(): void
    {
        $this->assertInvalidRefreshClaimRejected('auth_generation', '1');
    }

    public function test_refresh_rejects_boolean_generation_claim(): void
    {
        $this->assertInvalidRefreshClaimRejected('auth_generation', true);
    }

    public function test_refresh_rejects_missing_school_claim(): void
    {
        $this->assertInvalidRefreshClaimRejected('school_id', null, true);
    }

    public function test_refresh_rejects_incorrect_school_claim(): void
    {
        $this->assertInvalidRefreshClaimRejected(
            'school_id',
            $this->ids['other_school']
        );
    }

    public function test_refresh_rejects_null_generation_claim(): void
    {
        $this->assertInvalidRefreshClaimRejected('auth_generation', null);
    }

    public function test_refresh_rejects_fractional_generation_claim(): void
    {
        $this->assertInvalidRefreshClaimRejected('auth_generation', 1.5);
    }

    public function test_refresh_rejects_null_school_claim(): void
    {
        $this->assertInvalidRefreshClaimRejected('school_id', null);
    }

    public function test_refresh_accepts_valid_resigned_claim_control(): void
    {
        $login = $this->login()->assertOk();

        $originalToken = $login->json('token');

        $this->assertIsString($originalToken);
        $this->assertNotEmpty($originalToken);

        $claims = $this->decodeRefreshTestClaims($originalToken);

        $this->assertSame(1, $claims['auth_generation']);
        $this->assertSame($this->ids['school'], $claims['school_id']);

        $token = $this->signRefreshTestClaims($claims);

        $this->assertNotSame($originalToken, $token);

        $refresh = $this->withToken($token)
            ->postJson('/api/auth/refresh');

        $refresh->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $this->ids['user'])
            ->assertJsonPath('data.user.school.id', $this->ids['school']);

        $replacement = $refresh->json('data.token');

        $this->assertIsString($replacement);
        $this->assertNotEmpty($replacement);
        $this->assertNotSame($token, $replacement);

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        $this->withToken($replacement)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->ids['user']);
    }

    private function assertInvalidRefreshClaimRejected(
        string $claim,
        mixed $value,
        bool $remove = false
    ): void {
        $login = $this->login()->assertOk();

        $originalToken = $login->json('token');

        $this->assertIsString($originalToken);
        $this->assertNotEmpty($originalToken);

        $claims = $this->decodeRefreshTestClaims($originalToken);

        $this->assertSame(1, $claims['auth_generation']);
        $this->assertSame($this->ids['school'], $claims['school_id']);
        $this->assertArrayHasKey($claim, $claims);

        if ($remove) {
            unset($claims[$claim]);
        } else {
            $claims[$claim] = $value;
        }

        $token = $this->signRefreshTestClaims($claims);

        $this->assertNotSame($originalToken, $token);

        $decoded = $this->decodeRefreshTestClaims($token);

        if ($remove) {
            $this->assertArrayNotHasKey($claim, $decoded);
        } else {
            $this->assertArrayHasKey($claim, $decoded);
            $this->assertSame($value, $decoded[$claim]);
        }

        $this->assertRefreshRejectedWithoutAccountMutation($token);
    }

    private function signRefreshTestClaims(array $claims): string
    {
        $this->assertTrue(app()->environment('testing'));

        $claims['jti'] = (string) Str::uuid();

        $provider = app('tymon.jwt.provider.jwt');

        if (array_key_exists('sub', $claims)
            && ($claims['sub'] === null || is_bool($claims['sub']))) {
            $token = $this->signMalformedSubjectTestClaims($claims);
        } else {
            $token = $provider->encode($claims);
        }

        $this->assertIsString($token);
        $this->assertNotEmpty($token);

        // Verify the signature through the configured provider.
        $verified = $provider->decode($token);

        $this->assertIsArray($verified);

        // Verify that signing preserved every intended claim.
        $decoded = $this->decodeRefreshTestClaims($token);

        $this->assertCount(count($claims), $decoded);

        foreach ($claims as $name => $value) {
            $this->assertArrayHasKey($name, $decoded);
            $this->assertSame($value, $decoded[$name]);
        }

        return $token;
    }

    private function signMalformedSubjectTestClaims(array $claims): string
    {
        $this->assertTrue(app()->environment('testing'));

        SchoolBusinessTestDatabase::assertIsolated();

        $this->assertSame('HS256', config('jwt.algo'));
        $this->assertArrayHasKey('sub', $claims);
        $this->assertTrue(
            $claims['sub'] === null || is_bool($claims['sub'])
        );

        $secret = config('jwt.secret');

        $this->assertIsString($secret);
        $this->assertGreaterThanOrEqual(32, strlen($secret));

        $encode = static fn (string $value): string => rtrim(
            strtr(base64_encode($value), '+/', '-_'),
            '='
        );

        $header = $encode(json_encode([
            'typ' => 'JWT',
            'alg' => 'HS256',
        ], JSON_THROW_ON_ERROR));

        $payload = $encode(json_encode(
            $claims,
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
        ));

        $message = $header.'.'.$payload;

        $signature = $encode(hash_hmac(
            'sha256',
            $message,
            $secret,
            true
        ));

        return $message.'.'.$signature;
    }

    private function assertRefreshRejectedWithoutAccountMutation(string $token): void
    {
        $before = User::query()
            ->findOrFail($this->ids['user'])
            ->getRawOriginal();

        $response = $this->withToken($token)
            ->postJson('/api/auth/refresh');

        $response->assertUnauthorized()
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        $this->assertSame(
            $before,
            User::query()
                ->findOrFail($this->ids['user'])
                ->getRawOriginal()
        );
    }

    private function decodeRefreshTestClaims(string $token): array
    {
        $segments = explode('.', $token);

        $this->assertCount(3, $segments);

        $encoded = strtr($segments[1], '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);

        $decoded = base64_decode($encoded, true);

        $this->assertIsString($decoded);

        $claims = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($claims);

        return $claims;
    }

    public function test_middleware_rejects_missing_generation_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('auth_generation', null, true);
    }

    public function test_middleware_rejects_malformed_generation_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('auth_generation', '1abc');
    }

    public function test_middleware_rejects_zero_generation_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('auth_generation', 0);
    }

    public function test_middleware_rejects_negative_generation_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('auth_generation', -1);
    }

    public function test_middleware_rejects_numeric_string_generation_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('auth_generation', '1');
    }

    public function test_middleware_rejects_boolean_generation_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('auth_generation', true);
    }

    public function test_middleware_rejects_null_generation_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('auth_generation', null);
    }

    public function test_middleware_rejects_fractional_generation_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('auth_generation', 1.5);
    }

    public function test_middleware_rejects_mismatched_generation_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('auth_generation', 2);
    }

    public function test_middleware_rejects_missing_school_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('school_id', null, true);
    }

    public function test_middleware_rejects_incorrect_school_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected(
            'school_id',
            (string) Str::uuid()
        );
    }

    public function test_middleware_rejects_null_school_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('school_id', null);
    }

    public function test_middleware_rejects_missing_subject_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('sub', null, true);
    }

    public function test_middleware_rejects_null_subject_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('sub', null);
    }

    public function test_middleware_rejects_unknown_subject_claim(): void
    {
        $unknown = (string) Str::uuid();

        $this->assertFalse(
            User::query()->whereKey($unknown)->exists()
        );

        $this->assertInvalidMiddlewareClaimRejected('sub', $unknown);
    }

    public function test_middleware_rejects_boolean_subject_claim(): void
    {
        $this->assertInvalidMiddlewareClaimRejected('sub', true);
    }

    public function test_middleware_accepts_valid_resigned_claim_control(): void
    {
        $login = $this->login()->assertOk();
        $original = $login->json('token');

        $this->assertIsString($original);
        $this->assertNotEmpty($original);

        $claims = $this->decodeRefreshTestClaims($original);

        $this->assertSame(1, $claims['auth_generation']);
        $this->assertSame($this->ids['school'], $claims['school_id']);
        $this->assertSame(
            (string) $this->ids['user'],
            (string) $claims['sub']
        );

        $token = $this->signRefreshTestClaims($claims);

        $this->assertNotSame($original, $token);

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $this->ids['user'])
            ->assertJsonPath('data.user.school.id', $this->ids['school']);
    }

    private function assertInvalidMiddlewareClaimRejected(
        string $claim,
        mixed $value,
        bool $remove = false
    ): void {
        $login = $this->login()->assertOk();
        $original = $login->json('token');

        $this->assertIsString($original);
        $this->assertNotEmpty($original);

        $claims = $this->decodeRefreshTestClaims($original);

        $this->assertSame(1, $claims['auth_generation']);
        $this->assertSame($this->ids['school'], $claims['school_id']);
        $this->assertArrayHasKey($claim, $claims);

        if ($remove) {
            unset($claims[$claim]);
        } else {
            $claims[$claim] = $value;
        }

        $token = $this->signRefreshTestClaims($claims);

        $this->assertNotSame($original, $token);

        $decoded = $this->decodeRefreshTestClaims($token);

        if ($remove) {
            $this->assertArrayNotHasKey($claim, $decoded);
        } else {
            $this->assertArrayHasKey($claim, $decoded);
            $this->assertSame($value, $decoded[$claim]);
        }

        $before = User::query()
            ->findOrFail($this->ids['user'])
            ->getRawOriginal();

        $response = $this->withToken($token)
            ->getJson('/api/auth/me');

        $response->assertUnauthorized()
            ->assertExactJson([
                'success' => false,
                'message' => 'Unauthenticated.',
            ])
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('user')
            ->assertJsonMissingPath('data.user');

        $this->assertSame(
            $before,
            User::query()
                ->findOrFail($this->ids['user'])
                ->getRawOriginal()
        );

        // Rejection must not invalidate the original valid token.
        $this->withToken($original)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->ids['user']);
    }

    public function test_middleware_rejects_missing_issuer_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'iss',
            null,
            true
        );
    }

    public function test_middleware_rejects_missing_issued_at_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'iat',
            null,
            true
        );
    }

    public function test_middleware_rejects_missing_expiration_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'exp',
            null,
            true
        );
    }

    public function test_middleware_rejects_missing_not_before_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'nbf',
            null,
            true
        );
    }

    public function test_middleware_rejects_missing_token_identifier_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'jti',
            null,
            true
        );
    }

    public function test_middleware_rejects_missing_provider_identifier_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'prv',
            null,
            true
        );
    }

    public function test_middleware_rejects_incorrect_provider_identifier_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'prv',
            hash('sha256', 'unrelated-test-provider')
        );
    }

    public function test_refresh_rejects_missing_issuer_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'iss',
            null,
            true
        );
    }

    public function test_refresh_rejects_missing_issued_at_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'iat',
            null,
            true
        );
    }

    public function test_refresh_rejects_missing_expiration_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'exp',
            null,
            true
        );
    }

    public function test_refresh_rejects_missing_not_before_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'nbf',
            null,
            true
        );
    }

    public function test_refresh_rejects_missing_token_identifier_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'jti',
            null,
            true
        );
    }

    public function test_refresh_rejects_missing_provider_identifier_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'prv',
            null,
            true
        );
    }

    public function test_refresh_rejects_incorrect_provider_identifier_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'prv',
            hash('sha256', 'unrelated-test-provider')
        );
    }

    private function assertInvalidStandardClaimRejected(
        string $boundary,
        string $claim,
        mixed $value,
        bool $remove = false
    ): void {
        $this->assertTrue(app()->environment('testing'));

        SchoolBusinessTestDatabase::assertIsolated();

        $this->assertSame('HS256', config('jwt.algo'));
        $this->assertContains($boundary, ['middleware', 'refresh']);

        $login = $this->login()->assertOk();
        $original = $login->json('token');

        $this->assertIsString($original);
        $this->assertNotEmpty($original);

        $claims = $this->decodeRefreshTestClaims($original);

        $this->assertArrayHasKey($claim, $claims);
        $this->assertSame(1, $claims['auth_generation']);
        $this->assertSame($this->ids['school'], $claims['school_id']);
        $this->assertSame($this->ids['user'], $claims['sub']);

        $claims['jti'] = (string) Str::uuid();

        if ($remove) {
            unset($claims[$claim]);
        } else {
            $claims[$claim] = $value;
        }

        $secret = config('jwt.secret');

        $this->assertIsString($secret);
        $this->assertGreaterThanOrEqual(32, strlen($secret));

        $encode = static fn (string $value): string => rtrim(
            strtr(base64_encode($value), '+/', '-_'),
            '='
        );

        $header = $encode(json_encode([
            'typ' => 'JWT',
            'alg' => 'HS256',
        ], JSON_THROW_ON_ERROR));

        $payload = $encode(json_encode(
            $claims,
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
        ));

        $message = $header.'.'.$payload;

        $signature = $encode(hash_hmac(
            'sha256',
            $message,
            $secret,
            true
        ));

        $token = $message.'.'.$signature;

        $this->assertNotSame($original, $token);
        $this->assertSame(
            $claims,
            $this->decodeRefreshTestClaims($token)
        );

        $before = User::query()
            ->findOrFail($this->ids['user'])
            ->getRawOriginal();

        $response = $boundary === 'refresh'
            ? $this->withToken($token)->postJson('/api/auth/refresh')
            : $this->withToken($token)->getJson('/api/auth/me');

        $response->assertUnauthorized()
            ->assertExactJson([
                'success' => false,
                'message' => 'Unauthenticated.',
            ])
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('user')
            ->assertJsonMissingPath('data.user');

        $this->assertSame(
            $before,
            User::query()
                ->findOrFail($this->ids['user'])
                ->getRawOriginal()
        );

        $this->withToken($original)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->ids['user']);
    }

    public function test_middleware_rejects_empty_issuer_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'iss',
            ''
        );
    }

    public function test_middleware_rejects_boolean_issuer_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'iss',
            true
        );
    }

    public function test_middleware_rejects_empty_token_identifier_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'jti',
            ''
        );
    }

    public function test_middleware_rejects_boolean_token_identifier_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'jti',
            true
        );
    }

    public function test_middleware_rejects_null_issued_at_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'iat',
            null
        );
    }

    public function test_middleware_rejects_boolean_issued_at_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'iat',
            true
        );
    }

    public function test_middleware_rejects_string_issued_at_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'iat',
            (string) time()
        );
    }

    public function test_middleware_rejects_null_expiration_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'exp',
            null
        );
    }

    public function test_middleware_rejects_boolean_expiration_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'exp',
            true
        );
    }

    public function test_middleware_rejects_string_expiration_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'exp',
            (string) (time() + 3600)
        );
    }

    public function test_middleware_rejects_null_not_before_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'nbf',
            null
        );
    }

    public function test_middleware_rejects_boolean_not_before_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'nbf',
            true
        );
    }

    public function test_refresh_rejects_empty_issuer_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'iss',
            ''
        );
    }

    public function test_refresh_rejects_boolean_issuer_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'iss',
            true
        );
    }

    public function test_refresh_rejects_empty_token_identifier_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'jti',
            ''
        );
    }

    public function test_refresh_rejects_boolean_token_identifier_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'jti',
            true
        );
    }

    public function test_refresh_rejects_null_issued_at_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'iat',
            null
        );
    }

    public function test_refresh_rejects_boolean_issued_at_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'iat',
            true
        );
    }

    public function test_refresh_rejects_string_issued_at_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'iat',
            (string) time()
        );
    }

    public function test_refresh_rejects_null_expiration_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'exp',
            null
        );
    }

    public function test_refresh_rejects_boolean_expiration_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'exp',
            true
        );
    }

    public function test_refresh_rejects_string_expiration_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'exp',
            (string) (time() + 3600)
        );
    }

    public function test_refresh_rejects_null_not_before_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'nbf',
            null
        );
    }

    public function test_refresh_rejects_boolean_not_before_claim(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'nbf',
            true
        );
    }

    public function test_middleware_rejects_invalid_signature(): void
    {
        $this->assertInvalidSignatureRejected('middleware', false);
    }

    public function test_refresh_rejects_invalid_signature(): void
    {
        $this->assertInvalidSignatureRejected('refresh', false);
    }

    public function test_middleware_rejects_tampered_signed_payload(): void
    {
        $this->assertInvalidSignatureRejected('middleware', true);
    }

    public function test_refresh_rejects_tampered_signed_payload(): void
    {
        $this->assertInvalidSignatureRejected('refresh', true);
    }

    public function test_middleware_rejects_expired_token(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'exp',
            now()->subMinutes(10)->timestamp
        );
    }

    public function test_refresh_rejects_expired_token(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'exp',
            now()->subMinutes(10)->timestamp
        );
    }

    public function test_middleware_rejects_future_issued_at(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'iat',
            now()->addMinutes(10)->timestamp
        );
    }

    public function test_refresh_rejects_future_issued_at(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'iat',
            now()->addMinutes(10)->timestamp
        );
    }

    public function test_middleware_rejects_future_not_before(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'middleware',
            'nbf',
            now()->addMinutes(10)->timestamp
        );
    }

    public function test_refresh_rejects_future_not_before(): void
    {
        $this->assertInvalidStandardClaimRejected(
            'refresh',
            'nbf',
            now()->addMinutes(10)->timestamp
        );
    }

    private function assertInvalidSignatureRejected(
        string $boundary,
        bool $tamperPayload
    ): void {
        $this->assertTrue(app()->environment('testing'));

        SchoolBusinessTestDatabase::assertIsolated();

        $this->assertSame('HS256', config('jwt.algo'));
        $this->assertContains($boundary, ['middleware', 'refresh']);

        $original = $this->login()->assertOk()->json('token');

        $this->assertIsString($original);
        $this->assertNotEmpty($original);

        $segments = explode('.', $original);

        $this->assertCount(3, $segments);

        $claims = $this->decodeRefreshTestClaims($original);

        $this->assertSame($this->ids['user'], $claims['sub']);
        $this->assertSame($this->ids['school'], $claims['school_id']);
        $this->assertSame(1, $claims['auth_generation']);

        $encode = static fn (string $value): string => rtrim(
            strtr(base64_encode($value), '+/', '-_'),
            '='
        );

        $secret = config('jwt.secret');

        $this->assertIsString($secret);
        $this->assertGreaterThanOrEqual(32, strlen($secret));

        $originalSignature = $encode(hash_hmac(
            'sha256',
            $segments[0].'.'.$segments[1],
            $secret,
            true
        ));

        $this->assertSame($originalSignature, $segments[2]);

        if ($tamperPayload) {
            // Preserve identity and claim types, but alter the signed content.
            $claims['jti'] = (string) Str::uuid();

            $segments[1] = $encode(json_encode(
                $claims,
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
            ));
        } else {
            // Alter the signature without changing the original claims.
            $segments[2][0] = $segments[2][0] === 'A' ? 'B' : 'A';
        }

        $token = implode('.', $segments);

        $this->assertNotSame($original, $token);
        $this->assertSame($claims, $this->decodeRefreshTestClaims($token));

        $expectedSignature = $encode(hash_hmac(
            'sha256',
            $segments[0].'.'.$segments[1],
            $secret,
            true
        ));

        $this->assertNotSame($expectedSignature, $segments[2]);

        $before = User::query()
            ->findOrFail($this->ids['user'])
            ->getRawOriginal();

        $response = $boundary === 'refresh'
            ? $this->withToken($token)->postJson('/api/auth/refresh')
            : $this->withToken($token)->getJson('/api/auth/me');

        $response->assertUnauthorized()
            ->assertExactJson([
                'success' => false,
                'message' => 'Unauthenticated.',
            ])
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('user')
            ->assertJsonMissingPath('data.user');

        $this->assertSame(
            $before,
            User::query()
                ->findOrFail($this->ids['user'])
                ->getRawOriginal()
        );

        $this->withToken($original)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->ids['user']);
    }

    public function test_middleware_rejects_expired_token_after_successful_refresh(): void
    {
        $this->assertExpiredTokenRejectedAfterRefresh('middleware');
    }

    public function test_refresh_rejects_expired_token_after_successful_refresh(): void
    {
        $this->assertExpiredTokenRejectedAfterRefresh('refresh');
    }

    private function assertExpiredTokenRejectedAfterRefresh(
        string $boundary
    ): void {
        $original = $this->login()->assertOk()->json('token');

        $this->assertIsString($original);

        $claims = $this->decodeRefreshTestClaims($original);
        $claims['exp'] = now()->subMinutes(10)->timestamp;

        $expired = $this->signRefreshTestClaims($claims);

        $refresh = $this->withToken($original)
            ->postJson('/api/auth/refresh')
            ->assertOk();

        $rotated = $refresh->json('token');

        $this->assertIsString($rotated);
        $this->assertNotSame($original, $rotated);

        $before = User::query()
            ->findOrFail($this->ids['user'])
            ->getRawOriginal();

        $response = $boundary === 'refresh'
            ? $this->withToken($expired)->postJson('/api/auth/refresh')
            : $this->withToken($expired)->getJson('/api/auth/me');

        $response->assertUnauthorized()
            ->assertExactJson([
                'success' => false,
                'message' => 'Unauthenticated.',
            ])
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.user');

        $this->assertSame(
            $before,
            User::query()
                ->findOrFail($this->ids['user'])
                ->getRawOriginal()
        );

        $this->withToken($rotated)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->ids['user']);
    }

    public function test_refresh_does_not_inherit_unrelated_claims_from_previous_token(): void
    {
        $original = $this->login()->assertOk()->json('token');

        $this->assertIsString($original);

        $claims = $this->decodeRefreshTestClaims($original);

        $this->assertArrayNotHasKey(
            'auth_state_isolation_probe',
            $claims
        );

        $claims['auth_state_isolation_probe'] = (string) Str::uuid();

        $unrelated = $this->signRefreshTestClaims($claims);

        $this->withToken($unrelated)
            ->getJson('/api/auth/me')
            ->assertOk();

        $refresh = $this->withToken($original)
            ->postJson('/api/auth/refresh')
            ->assertOk();

        $rotated = $refresh->json('token');

        $this->assertIsString($rotated);

        $rotatedClaims = $this->decodeRefreshTestClaims($rotated);

        $this->assertArrayNotHasKey(
            'auth_state_isolation_probe',
            $rotatedClaims
        );

        $this->assertSame($this->ids['user'], $rotatedClaims['sub']);
        $this->assertSame($this->ids['school'], $rotatedClaims['school_id']);

        $this->withToken($rotated)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->ids['user']);
    }

    public function test_missing_authorization_is_rejected_after_successful_authentication(): void
    {
        $original = $this->login()->assertOk()->json('token');

        $this->assertIsString($original);

        $this->withToken($original)
            ->getJson('/api/auth/me')
            ->assertOk();

        $this->withoutHeader('Authorization')
            ->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertExactJson([
                'success' => false,
                'message' => 'Unauthenticated.',
            ])
            ->assertJsonMissingPath('data.user');

        $this->withoutHeader('Authorization')
            ->postJson('/api/auth/refresh')
            ->assertUnauthorized()
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('data.token');

        $this->withToken($original)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->ids['user']);
    }

    public function test_login_failures_are_generic_and_validation_is_stable(): void
    {
        $this->postJson('/api/auth/login', [])->assertStatus(422)
            ->assertJsonPath('message', 'The given data was invalid.')
            ->assertJsonValidationErrors(['username', 'password']);

        $wrongUser = $this->postJson('/api/auth/login', ['username' => 'does-not-exist', 'password' => 'wrong']);
        $wrongPassword = $this->postJson('/api/auth/login', ['username' => 'contract-user', 'password' => 'wrong']);
        $wrongUser->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
        $wrongPassword->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
        $this->assertSame($wrongUser->json(), $wrongPassword->json());
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'authentication_login_failed')->count());
        $this->assertFalse(DB::table('audit_logs')->whereNotNull('old_values')->orWhereNotNull('new_values')->exists());
    }

    public function test_inactive_locked_suspended_and_deleted_users_are_denied_generically(): void
    {
        foreach ([
            ['active' => false],
            ['account_locked_until' => now()->addMinute()],
            ['suspended_at' => now()],
            ['is_deleted' => true],
        ] as $state) {
            DB::table('users')->where('id', $this->ids['user'])->update(array_merge([
                'active' => true, 'account_locked_until' => null, 'suspended_at' => null, 'is_deleted' => false,
            ], $state));
            $this->login()->assertUnauthorized()->assertExactJson(['success' => false, 'message' => 'Unauthenticated.']);
        }
    }

    public function test_unavailable_school_is_denied_without_leaking_lifecycle_details(): void
    {
        DB::table('schools')->where('id', $this->ids['school'])->update(['active' => false, 'lifecycle_state' => 'suspended']);
        $this->login()->assertForbidden()->assertExactJson(['success' => false, 'message' => 'Access is unavailable.']);
    }

    public function test_logout_revokes_the_token_and_effective_permission_resolution_is_centralized(): void
    {
        $token = $this->login()->json('token');
        $user = User::findOrFail($this->ids['user']);
        $this->assertTrue(app(AuthContextService::class)->hasPermission($user, 'approve_lesson_plans'));
        $this->assertFalse(app(AuthContextService::class)->hasPermission($user, 'manage_other_school'));

        $this->withToken($token)->postJson('/api/auth/logout')
            ->assertOk()->assertExactJson(['success' => true, 'message' => 'Successfully logged out']);
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
        $this->withToken($token)->postJson('/api/auth/refresh')->assertUnauthorized();
    }

    public function test_school_password_lockout_lifecycle(): void
    {
        $this->withoutMiddleware(
            ThrottleRequests::class
        );

        $this->freezeSecond();

        $user = User::findOrFail($this->ids['user']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/auth/login', [
                'username' => 'contract-user',
                'password' => 'incorrect-password',
            ])->assertUnauthorized()
                ->assertExactJson([
                    'success' => false,
                    'message' => 'Unauthenticated.',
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

        $this->login()->assertUnauthorized();

        $this->postJson('/api/auth/login', [
            'username' => 'contract-user',
            'password' => 'incorrect-password',
        ])->assertUnauthorized();

        $user->refresh();

        $this->assertSame(5, (int) $user->failed_login_attempts);

        $this->assertTrue(
            $user->account_locked_until->equalTo($lockedUntil)
        );

        $this->travel(11)->minutes();

        $this->login()->assertOk();

        $user->refresh();

        $this->assertSame(0, (int) $user->failed_login_attempts);
        $this->assertNull($user->account_locked_until);
    }

    public function test_school_password_failure_after_expired_lock_starts_fresh_allowance(): void
    {
        $user = User::findOrFail($this->ids['user']);

        $user->forceFill([
            'failed_login_attempts' => 5,
            'last_failed_login' => now()->subMinutes(16),
            'account_locked_until' => now()->subMinute(),
        ])->save();

        $this->postJson('/api/auth/login', [
            'username' => 'contract-user',
            'password' => 'incorrect-password',
        ])->assertUnauthorized();

        $user->refresh();

        $this->assertSame(1, (int) $user->failed_login_attempts);
        $this->assertNull($user->account_locked_until);
    }

    public function test_existing_jwt_cannot_access_or_refresh_during_account_lock(): void
    {
        $login = $this->login()->assertOk();
        $token = $login->json('token');

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk();

        User::findOrFail($this->ids['user'])->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save();

        $me = $this->withToken($token)
            ->getJson('/api/auth/me');

        $this->assertContains($me->status(), [401, 403]);

        $refresh = $this->withToken($token)
            ->postJson('/api/auth/refresh');

        $this->assertContains($refresh->status(), [401, 403]);
        $refresh->assertJsonMissingPath('token');
        $refresh->assertJsonMissingPath('data.token');
    }

    public function test_successful_school_login_resets_failed_password_counter(): void
    {
        $user = User::findOrFail($this->ids['user']);

        $user->forceFill([
            'failed_login_attempts' => 4,
            'last_failed_login' => now(),
            'account_locked_until' => null,
        ])->save();

        $this->login()->assertOk();

        $user->refresh();

        $this->assertSame(0, (int) $user->failed_login_attempts);
        $this->assertNull($user->account_locked_until);
    }

    private function login()
    {
        return $this->postJson('/api/auth/login', ['username' => 'contract-user', 'password' => 'correct-password']);
    }

    private function grant(string $roleKey, array $permissions): void
    {
        foreach ($permissions as $name) {
            $permissionId = $this->permission($name);
            DB::table('role_permissions')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'role_id' => $this->ids[$roleKey],
                'permission_id' => $permissionId, 'created_at' => now(),
            ]);
        }
    }

    private function permission(string $name): string
    {
        $id = DB::table('permissions')->where('permission_name', $name)->value('id');
        if ($id) {
            return $id;
        }

        $id = (string) Str::uuid();
        DB::table('permissions')->insert(['id' => $id, 'permission_name' => $name, 'created_at' => now()]);

        return $id;
    }

    public function test_batch_b_cancelled_failure_save_throws_and_preserves_row(): void
    {
        $this->assertBatchBRejectedWrite(false, true);
    }

    public function test_batch_b_cancelled_success_save_throws_and_preserves_row(): void
    {
        $this->assertBatchBRejectedWrite(true, true);
    }

    public function test_batch_b_suppressed_postgresql_update_throws_and_preserves_row(): void
    {
        $this->freezeSecond();
        $user = User::findOrFail($this->ids['user']);
        $connection = $user->getConnection();
        $before = $user->getRawOriginal();

        $connection->unprepared(<<<'SQL'
            CREATE FUNCTION pg_temp.batch_b_suppress_update() RETURNS trigger
            LANGUAGE plpgsql AS $function$
            BEGIN
                RETURN NULL;
            END;
            $function$
            SQL);

        $key = $connection->getPdo()->quote((string) $user->getKey());
        $connection->unprepared(<<<SQL
            CREATE TRIGGER batch_b_suppress_update
            BEFORE UPDATE ON users FOR EACH ROW
            WHEN (OLD.id = {$key}) EXECUTE FUNCTION pg_temp.batch_b_suppress_update()
            SQL);

        try {
            app(AccountLockoutService::class)->recordFailure($user);
            $this->fail('A suppressed account update returned normally.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Account lockout state could not be verified.', $exception->getMessage());
        } finally {
            $connection->unprepared('DROP TRIGGER batch_b_suppress_update ON users');
            $connection->unprepared('DROP FUNCTION pg_temp.batch_b_suppress_update()');
        }

        $this->assertSame($before, $user->fresh()->getRawOriginal());
    }

    public function test_batch_b_incorrect_failure_counter_rolls_back(): void
    {
        $this->assertBatchBRejectedWrite(false, false, ['failed_login_attempts' => 1]);
    }

    public function test_batch_b_incorrect_lock_timestamp_rolls_back(): void
    {
        $this->assertBatchBRejectedWrite(false, false, ['account_locked_until' => null]);
    }

    public function test_batch_b_incorrect_success_timestamp_rolls_back(): void
    {
        $this->assertBatchBRejectedWrite(true, false, ['last_login' => null]);
    }

    public function test_batch_b_verified_failure_and_success_preserve_unrelated_attributes(): void
    {
        $this->freezeSecond();
        $user = User::findOrFail($this->ids['user']);
        $service = app(AccountLockoutService::class);
        $unrelated = array_flip(['id', 'school_id', 'role_id', 'username', 'email', 'password_hash', 'auth_generation']);

        $this->assertTrue($service->recordFailure($user));
        $failed = $user->fresh();
        $this->assertSame(1, (int) $failed->failed_login_attempts);
        $this->assertTrue($failed->last_failed_login->equalTo(now()));
        $this->assertNull($failed->account_locked_until);

        $returned = $service->recordSuccessfulLogin($failed);
        $this->assertInstanceOf(User::class, $returned);
        $persisted = $user->fresh();
        $this->assertSame(0, (int) $persisted->failed_login_attempts);
        $this->assertNull($persisted->account_locked_until);
        $this->assertSame(now()->format('Y-m-d H:i:s'), (string) $persisted->getRawOriginal('last_login'));
        $this->assertSame($failed->getRawOriginal('last_failed_login'), $persisted->getRawOriginal('last_failed_login'));
        $this->assertSame(
            array_intersect_key($user->getRawOriginal(), $unrelated),
            array_intersect_key($persisted->getRawOriginal(), $unrelated),
        );
    }

    private function assertBatchBRejectedWrite(bool $success, bool $cancel, array $rewrite = []): void
    {
        $this->freezeSecond();
        config(['authentication_security.password_lockout.max_attempts' => 5]);
        $user = User::findOrFail($this->ids['user']);
        $user->forceFill([
            'failed_login_attempts' => 4,
            'last_failed_login' => now()->subMinute(),
            'account_locked_until' => null,
            'last_login' => now()->subHour(),
        ])->save();
        $before = $user->fresh()->getRawOriginal();
        $dispatcher = User::getEventDispatcher();
        User::setEventDispatcher(clone $dispatcher);
        $observed = false;

        try {
            if ($cancel) {
                User::saving(function (User $saving) use ($user, &$observed): ?bool {
                    if ($saving->is($user)) {
                        $observed = true;

                        return false;
                    }

                    return null;
                });
            } else {
                User::saved(function (User $saved) use ($user, $rewrite, &$observed): void {
                    if ($saved->is($user)) {
                        $affected = $saved->getConnection()->table($saved->getTable())
                            ->where($saved->getKeyName(), $saved->getKey())
                            ->update($rewrite);
                        $observed = $affected === 1;
                    }
                });
            }

            $service = app(AccountLockoutService::class);
            try {
                if ($success) {
                    $service->recordSuccessfulLogin($user);
                } else {
                    $service->recordFailure($user);
                }

                $this->fail('An unverified account lockout write returned normally.');
            } catch (\RuntimeException $exception) {
                $this->assertSame(
                    $cancel ? 'Account lockout state could not be saved.' : 'Account lockout state could not be verified.',
                    $exception->getMessage(),
                );
            }
        } finally {
            User::setEventDispatcher($dispatcher);
        }

        $this->assertTrue($observed);
        $this->assertSame($before, $user->fresh()->getRawOriginal());
    }

    public function test_account_lockout_service_records_sequential_failures(): void
    {
        $this->freezeSecond();

        $user = User::findOrFail($this->ids['user']);

        $service = app(AccountLockoutService::class);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->assertTrue($service->recordFailure($user));

            $user->refresh();

            $this->assertSame(
                $attempt,
                (int) $user->failed_login_attempts
            );

            $this->assertNull($user->account_locked_until);

            $this->assertTrue(
                $user->last_failed_login->equalTo(now())
            );
        }
    }

    public function test_account_lockout_service_locks_on_fifth_failure(): void
    {
        $this->freezeSecond();

        $user = User::findOrFail($this->ids['user']);

        $user->forceFill([
            'failed_login_attempts' => 4,
            'last_failed_login' => now(),
            'account_locked_until' => null,
        ])->save();

        $service = app(AccountLockoutService::class);

        $this->assertTrue($service->recordFailure($user));

        $user->refresh();

        $this->assertSame(5, (int) $user->failed_login_attempts);

        $this->assertNotNull($user->account_locked_until);

        $this->assertTrue(
            $user->account_locked_until->equalTo(
                now()->addMinutes(15)
            )
        );

        $this->assertFalse($service->canAttempt($user));
    }

    public function test_account_lockout_service_preserves_active_lock(): void
    {
        $this->freezeSecond();

        $user = User::findOrFail($this->ids['user']);

        $user->forceFill([
            'failed_login_attempts' => 4,
            'last_failed_login' => now(),
            'account_locked_until' => null,
        ])->save();

        $stale = $user->fresh();

        $service = app(AccountLockoutService::class);

        $this->assertTrue($service->recordFailure($user));

        $user->refresh();

        $before = $user->getRawOriginal();

        $this->travel(5)->minutes();

        $this->assertFalse($service->recordFailure($stale));

        $this->assertSame(
            $before,
            $user->fresh()->getRawOriginal()
        );
    }

    public function test_account_lockout_service_restarts_allowance_after_expiry(): void
    {
        $this->freezeSecond();

        $user = User::findOrFail($this->ids['user']);

        $user->forceFill([
            'failed_login_attempts' => 5,
            'last_failed_login' => now()->subMinutes(16),
            'account_locked_until' => now()->subMinute(),
        ])->save();

        $service = app(AccountLockoutService::class);

        $this->assertTrue($service->canAttempt($user));

        $this->assertTrue($service->recordFailure($user));

        $user->refresh();

        $this->assertSame(1, (int) $user->failed_login_attempts);

        $this->assertNull($user->account_locked_until);

        $this->assertTrue(
            $user->last_failed_login->equalTo(now())
        );
    }

    public function test_account_lockout_service_rejects_stale_password_snapshot(): void
    {
        $user = User::findOrFail($this->ids['user']);

        $stale = $user->fresh();

        $user->forceFill([
            'password_hash' => Hash::make(
                'Replacement#Password99'
            ),
        ])->save();

        $before = $user->fresh()->getRawOriginal();

        $service = app(AccountLockoutService::class);

        $this->assertFalse(
            $service->matchesCredentialSnapshot(
                $user->fresh(),
                $stale
            )
        );

        $this->assertFalse($service->recordFailure($stale));

        $this->assertSame(
            $before,
            $user->fresh()->getRawOriginal()
        );
    }

    public function test_account_lockout_service_rejects_stale_auth_generation(): void
    {
        $user = User::findOrFail($this->ids['user']);

        $stale = $user->fresh();

        $user->forceFill([
            'auth_generation' => (int) $user->auth_generation + 1,
        ])->save();

        $before = $user->fresh()->getRawOriginal();

        $service = app(AccountLockoutService::class);

        $this->assertFalse($service->recordFailure($stale));

        $this->assertSame(
            $before,
            $user->fresh()->getRawOriginal()
        );
    }

    public function test_account_lockout_service_rejects_newly_suspended_account(): void
    {
        $user = User::findOrFail($this->ids['user']);

        $stale = $user->fresh();

        $user->forceFill([
            'suspended_at' => now(),
        ])->save();

        $before = $user->fresh()->getRawOriginal();

        $service = app(AccountLockoutService::class);

        $this->assertFalse(
            $service->canAttempt($user->fresh())
        );

        $this->assertFalse($service->recordFailure($stale));

        $this->assertSame(
            $before,
            $user->fresh()->getRawOriginal()
        );
    }

    public function test_account_lockout_service_respects_configured_policy(): void
    {
        $this->freezeSecond();

        config([
            'authentication_security.password_lockout.max_attempts' => 2,
            'authentication_security.password_lockout.duration_minutes' => 7,
        ]);

        $user = User::findOrFail($this->ids['user']);

        $service = app(AccountLockoutService::class);

        $this->assertTrue($service->recordFailure($user));

        $user->refresh();

        $this->assertSame(1, (int) $user->failed_login_attempts);

        $this->assertNull($user->account_locked_until);

        $this->assertTrue($service->recordFailure($user));

        $user->refresh();

        $this->assertSame(2, (int) $user->failed_login_attempts);

        $this->assertNotNull($user->account_locked_until);

        $this->assertTrue(
            $user->account_locked_until->equalTo(
                now()->addMinutes(7)
            )
        );
    }
}

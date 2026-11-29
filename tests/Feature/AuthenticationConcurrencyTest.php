<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuthenticationChallenge;
use App\Models\AuthenticationSession;
use App\Models\User;
use App\Services\Administrator\AdministratorPortalAccessService;
use App\Services\Administrator\AdministratorUserService;
use App\Services\Auth\AuthenticationJwtClaims;
use App\Services\Auth\AuthenticationCredentialBindingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\AuthenticationConcurrencyRunner;
use Tests\Support\SchoolBusinessTestDatabase;
use Tests\TestCase;

class AuthenticationConcurrencyTest extends TestCase
{
    private ?string $fixtureSchoolId = null;

    private ?string $fixtureUserId = null;

    private bool $safeEnvironment = false;

    private ?string $ul08ActorId = null;

    private ?string $auth008ReplacementUserId = null;

    private ?string $auth008RoleId = null;

    private ?string $auth008SubscriptionId = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            ! app()->environment('testing')
            || app()->configurationIsCached()
            || config('database.default') !== 'pgsql'
            || filled(config('database.connections.pgsql.url'))
            || DB::connection()->getDriverName() !== 'pgsql'
            || DB::connection()->getDatabaseName() !== 'shuleos_assessment_fk_test'
            || DB::selectOne('select current_database() as name')->name !== 'shuleos_assessment_fk_test'
            || DB::transactionLevel() !== 0
        ) {
            throw new RuntimeException(
                'Unsafe authentication concurrency test environment.'
            );
        }

        $this->safeEnvironment = true;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->safeEnvironment) {
                DB::transaction(function (): void {
                    if ($this->auth008ReplacementUserId !== null) {
                        DB::table('audit_logs')->where('user_id', $this->auth008ReplacementUserId)->delete();
                        DB::table('authentication_sessions')->where('user_id', $this->auth008ReplacementUserId)->delete();
                        DB::table('authentication_challenges')->where('user_id', $this->auth008ReplacementUserId)->delete();
                        DB::table('users')->where('id', $this->auth008ReplacementUserId)->delete();
                    }
                    if ($this->ul08ActorId !== null) {
                        DB::table('audit_logs')->where('user_id', $this->ul08ActorId)->delete();
                        DB::table('users')->where('id', $this->ul08ActorId)->delete();
                    }
                    if ($this->fixtureUserId !== null) {
                        DB::table('audit_logs')
                            ->where('user_id', $this->fixtureUserId)
                            ->delete();

                        DB::table('authentication_sessions')
                            ->where('user_id', $this->fixtureUserId)
                            ->delete();

                        DB::table('authentication_challenges')
                            ->where('user_id', $this->fixtureUserId)
                            ->delete();

                        DB::table('users')
                            ->where('id', $this->fixtureUserId)
                            ->delete();
                    }

                    if ($this->fixtureSchoolId !== null) {
                        if ($this->auth008SubscriptionId !== null) {
                            DB::table('school_subscriptions')->where('id', $this->auth008SubscriptionId)->delete();
                        }
                        if ($this->auth008RoleId !== null) {
                            DB::table('role_permissions')->where('role_id', $this->auth008RoleId)->delete();
                            DB::table('roles')->where('id', $this->auth008RoleId)->delete();
                        }
                        DB::table('schools')
                            ->where('id', $this->fixtureSchoolId)
                            ->delete();
                    }
                });
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_concurrent_school_failures_do_not_lose_attempts(): void
    {
        $this->assertConcurrentFailures('school', 3);
    }

    #[TestWith(['recover'])]
    #[TestWith(['platform-reissue'])]
    #[TestWith(['school-reissue'])]
    public function test_auth008_credential_writer_blocks_and_rejects_real_delivery_confirmation(string $operation): void
    {
        SchoolBusinessTestDatabase::assertIsolated(committedFixtures: true);
        $platform = $operation === 'recover';
        $ownerRole = DB::table('roles')->where('role_name', 'Platform Owner')
            ->whereNull('school_id')->where('system_role', true)->where('active', true)->sole();
        $schoolRole = DB::table('roles')->where('role_name', 'School Admin')
            ->whereNull('school_id')->where('system_role', true)->where('active', true)->sole();
        if ($platform) {
            $this->assertFalse(User::query()->where('role_id', $ownerRole->id)->exists(),
                'Password recovery requires a fixture-only owner role in the isolated database.');
        }
        $user = $this->createFixture($platform ? 'platform' : 'school', 0);
        if ($operation === 'school-reissue') {
            $this->auth008SubscriptionId = (string) Str::uuid();
            DB::table('school_subscriptions')->insert([
                'id' => $this->auth008SubscriptionId, 'school_id' => $user->school_id,
                'status' => 'TRIAL', 'is_trial' => true, 'amount_paid' => 0, 'source' => 'TRIAL',
                'start_date' => now()->subDay()->toDateString(),
                'expiry_date' => now()->addWeek()->toDateString(), 'created_at' => now(),
            ]);
            $this->auth008RoleId = (string) Str::uuid();
            DB::table('roles')->insert([
                'id' => $this->auth008RoleId, 'role_name' => 'School-Admin', 'school_id' => $user->school_id,
                'active' => true, 'system_role' => false, 'created_at' => now(),
            ]);
            $permissions = DB::table('permissions')->whereIn('permission_name', [
                'access_administrator_portal', 'create_school_users', 'activate_school_users',
            ])->pluck('id');
            $this->assertCount(3, $permissions);
            foreach ($permissions as $permission) {
                DB::table('role_permissions')->insert([
                    'id' => (string) Str::uuid(), 'role_id' => $this->auth008RoleId,
                    'permission_id' => $permission, 'created_at' => now(),
                ]);
            }
        }
        $user->forceFill([
            'role_id' => $this->auth008RoleId ?? ($operation === 'platform-reissue' ? $schoolRole->id : $user->role_id),
            'first_login' => true,
            'temporary_password' => true,
            'temporary_password_expires_at' => now()->addHour(),
            'force_password_reset_at' => now(),
            'mfa_enabled' => $platform,
            'requires_school_code' => $operation === 'school-reissue',
            'created_at' => now()->subMinutes(2),
        ])->saveOrFail();
        $user->refresh();
        $writer = ['scope' => 'auth008-credential-writer', 'operation' => $operation, 'target_id' => $user->id];
        $session = null;
        if ($platform) {
            $session = AuthenticationSession::create([
                'id' => (string) Str::uuid(), 'user_id' => $user->id,
                'token_jti_hash' => hash('sha256', Str::random(64)),
                'authenticated_at' => now(), 'last_seen_at' => now(),
            ]);
        } else {
            $actor = $user->replicate()->forceFill([
                'id' => (string) Str::uuid(),
                'school_id' => $operation === 'platform-reissue' ? null : $user->school_id,
                'role_id' => $operation === 'platform-reissue' ? $ownerRole->id : $this->auth008RoleId,
                'username' => 'auth008-actor-'.Str::lower(Str::random(12)),
                'email' => Str::random(16).'@example.test',
                'first_login' => false, 'temporary_password' => false,
                'temporary_password_expires_at' => null, 'force_password_reset_at' => null,
                'requires_school_code' => false, 'mfa_enabled' => $operation === 'platform-reissue',
                'activated_at' => now(), 'email_verified_at' => now(),
            ]);
            $actor->saveOrFail();
            $this->ul08ActorId = $actor->id;
            $writer['actor_id'] = $actor->id;
        }

        $race = (new AuthenticationConcurrencyRunner)->run($user->id, [
            $writer, ['scope' => 'auth008-delivery', 'target_id' => $user->id],
        ], ordered: true);
        fwrite(STDOUT, PHP_EOL.'AUTH-008 '.json_encode([
            'operation' => $operation, 'parent' => $race['parent_pid'], 'workers' => $race['worker_pids'],
            'delivery_blockers' => $race['blocking_pids'], 'delivery_rejected' => $race['responses'][1]['rejected'],
        ], JSON_THROW_ON_ERROR).PHP_EOL);
        $this->assertTrue($race['contention_verified']);
        $this->assertCount(3, array_unique([$race['parent_pid'], ...$race['worker_pids']]));
        $this->assertContains($race['worker_pids'][0], $race['blocking_pids']);
        [$mutation, $delivery] = $race['responses'];
        $this->assertTrue($delivery['rejected']);
        $this->assertSame($mutation['challenge_id'], $delivery['challenge_id']);
        $challenge = AuthenticationChallenge::query()->where('user_id', $user->id)->sole();
        $this->assertNotNull($challenge->consumed_at);
        $this->assertSame($user->auth_generation, $challenge->auth_generation);
        $this->assertSame($user->auth_generation + 1, $mutation['generation']);
        $this->assertSame($mutation['generation'], $user->fresh()->auth_generation);
        $this->assertNotSame($user->password_hash, $user->fresh()->password_hash);
        $this->assertNull($user->fresh()->activated_at);
        $this->assertFalse(AuthenticationSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->exists());
        if ($session) {
            $this->assertSame('platform_owner_password_recovery', $session->fresh()->revocation_reason);
        }
    }

    #[TestWith(['school', false, 'activation'])]
    #[TestWith(['platform', false, 'activation'])]
    #[TestWith(['school', true, 'activation'])]
    #[TestWith(['platform', true, 'activation'])]
    #[TestWith(['school', true, 'first_login'])]
    #[TestWith(['platform', true, 'first_login'])]
    #[TestWith(['school', false, 'activation', 'owner'])]
    #[TestWith(['platform', false, 'activation', 'owner'])]
    #[TestWith(['school', false, 'first_login', 'nonce'])]
    #[TestWith(['platform', false, 'first_login', 'nonce'])]
    #[TestWith(['school', false, 'activation', 'binding'])]
    #[TestWith(['platform', false, 'activation', 'binding'])]
    public function test_challenge_flows_lock_user_first_and_recheck_expiry(
        string $tenant, bool $expire, string $purpose, ?string $change = null
    ): void
    {
        $user = $this->createFixture($tenant, 0);
        $before = now()->startOfSecond();
        $user->forceFill([
            'first_login' => true,
            'temporary_password' => true,
            'temporary_password_expires_at' => $before->copy()->addHour(),
            'force_password_reset_at' => $before,
            'mfa_enabled' => $tenant === 'platform',
        ])->saveOrFail();
        $nonce = Str::random(64);
        $challenge = AuthenticationChallenge::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'school_id' => $user->school_id,
            'purpose' => $purpose,
            'otp_hash' => Hash::make('000000'),
            'last_sent_at' => $before,
            'challenge_nonce_hash' => hash_hmac('sha256', $nonce, (string) config('app.key')),
            'expires_at' => $before->copy()->addSecond(),
            ...app(AuthenticationCredentialBindingService::class)->attributesFor($user->fresh()),
        ]);
        if ($change === 'owner') {
            $replacement = $user->replicate()->forceFill([
                'id' => (string) Str::uuid(),
                'username' => 'auth-race-'.Str::lower(Str::random(12)),
                'email' => Str::random(16).'@example.test',
            ]);
            $replacement->saveOrFail();
            $this->auth008ReplacementUserId = $replacement->id;
        }
        $mutation = match ($change) {
            'owner' => ['user_id' => $this->auth008ReplacementUserId],
            'nonce' => ['challenge_nonce_hash' => hash('sha256', Str::random(64))],
            'binding' => ['credential_fingerprint' => hash('sha256', Str::random(64))],
            null => [],
        };
        $request = [
            'scope' => 'challenge-lock-order',
            'tenant' => $tenant,
            'challenge_id' => $challenge->id,
            'purpose' => $purpose,
            'nonce' => $nonce,
            'expire' => $expire,
            'before' => $before->toIso8601String(),
            'after' => $before->copy()->addSeconds(2)->toIso8601String(),
        ];
        $probe = null;
        $race = (new AuthenticationConcurrencyRunner)->run($user->id, [$request, $request],
            function (int $parent, array $workers) use ($challenge, &$probe, $expire, $mutation): void {
                $blockers = [];
                foreach ($workers as $pid) {
                    $blockers[$pid] = DB::selectOne('select pg_blocking_pids(cast(? as integer))::text as pids', [$pid])->pids;
                }
                $probe = ['parent' => $parent, 'workers' => $workers, 'blockers' => $blockers];
                if ($mutation !== []) {
                    DB::statement("SET LOCAL lock_timeout = '2s'");
                    DB::table('authentication_challenges')->where('id', $challenge->id)->update($mutation);
                    return;
                }
                if ($expire) {
                    return;
                }

                // Model the recovery direction (user -> challenge) without
                // leaving a deadlock cycle running on the test database.
                DB::beginTransaction();
                try {
                    DB::table('authentication_challenges')->where('id', $challenge->id)
                        ->lock('for update nowait')->sole();
                    $probe['challenge_lock'] = 'acquired';
                } catch (QueryException $exception) {
                    if ($exception->getCode() !== '55P03') {
                        throw $exception;
                    }
                    $probe['challenge_lock'] = '55P03';
                } finally {
                    DB::rollBack();
                }
            });
        fwrite(STDOUT, PHP_EOL.'AUTH-008 '.json_encode([
            'tenant' => $tenant, 'purpose' => $purpose, 'expiry_case' => $expire, 'mutation' => $change, 'locks' => $probe,
            'results' => $race['responses'],
        ], JSON_THROW_ON_ERROR).PHP_EOL);
        $this->assertTrue($race['contention_verified']);
        $this->assertCount(3, array_unique([$race['parent_pid'], ...$race['worker_pids']]));
        if (! $expire && $mutation === []) {
            $this->assertSame('acquired', $probe['challenge_lock'], json_encode($probe, JSON_THROW_ON_ERROR));
            $this->assertCount(1, array_filter(array_column($race['responses'], 'accepted')));

            return;
        }

        $this->assertSame([$expire, $expire], array_column($race['responses'], 'clock_advanced'));
        $this->assertSame([false, false], array_column($race['responses'], 'accepted'));
        $current = $user->fresh();
        $this->assertSame($user->password_hash, $current->password_hash);
        $this->assertSame($user->auth_generation, $current->auth_generation);
        $this->assertTrue($current->first_login);
        $this->assertNull($current->activated_at);
        $currentChallenge = $challenge->fresh();
        $this->assertNull($currentChallenge->consumed_at);
        $this->assertSame($purpose, $currentChallenge->purpose);
        $this->assertSame($mutation['challenge_nonce_hash'] ?? $challenge->challenge_nonce_hash, $currentChallenge->challenge_nonce_hash);
        $this->assertSame($mutation['user_id'] ?? $user->id, $currentChallenge->user_id);
        $this->assertSame($mutation['credential_fingerprint'] ?? $challenge->credential_fingerprint, $currentChallenge->credential_fingerprint);
        $this->assertSame(0, (int) $currentChallenge->failed_attempts);
        $fixtureIds = array_filter([$user->id, $this->auth008ReplacementUserId]);
        $this->assertSame(1, AuthenticationChallenge::query()->whereIn('user_id', $fixtureIds)->count());
        $this->assertFalse(DB::table('authentication_sessions')->whereIn('user_id', $fixtureIds)->exists());
        if (isset($replacement)) {
            $replacementAfter = $replacement->fresh();
            $this->assertSame($replacement->password_hash, $replacementAfter->password_hash);
            $this->assertSame($replacement->auth_generation, $replacementAfter->auth_generation);
            $this->assertNull($replacementAfter->activated_at);
        }
    }

    #[TestWith(['refresh', 'refresh'])]
    #[TestWith(['refresh', 'logout'])]
    #[TestWith(['logout', 'refresh'])]
    public function test_jwt_revocation_serializes_concurrent_requests(string $first, string $second): void
    {
        $user = $this->createFixture('school', 0);
        config([
            'jwt.secret' => str_repeat('authentication-concurrency-test-', 3),
            'jwt.postgres_blacklist' => true,
            'jwt.blacklist_enabled' => true,
            'jwt.blacklist_grace_period' => 0,
        ]);
        $token = JWTAuth::fromUser($user);
        $digest = hash('sha256', AuthenticationJwtClaims::fromUnverifiedToken($token)['jti']);
        $entry = DB::table('public.jwt_revocations')
            ->where('security_domain', 'shuleos-api')->where('token_digest', $digest);

        try {
            $requests = array_map(
                fn (string $operation) => ['scope' => 'jwt-revocation', 'operation' => $operation, 'token' => $token],
                [$first, $second],
            );
            $race = (new AuthenticationConcurrencyRunner)->run($user->id, $requests, ordered: true);
            $this->assertTrue($race['contention_verified']);
            $this->assertCount(3, array_unique([$race['parent_pid'], ...$race['worker_pids']]));
            $this->assertSame([200, 401], array_column($race['responses'], 'status'));
            $this->assertNull($race['responses'][1]['token']);
            $this->assertSame(1, $entry->count());
            $replacement = $race['responses'][0]['token'];
            if ($first === 'refresh') {
                $this->assertIsString($replacement);
                $this->assertNotSame($digest, hash('sha256', JWTAuth::setToken($replacement)->getPayload()['jti']));
            } else {
                $this->assertNull($replacement);
            }
        } finally {
            $entry->delete();
        }
    }

    public function test_concurrent_platform_failures_do_not_lose_attempts(): void
    {
        $this->assertConcurrentFailures('platform', 3);
    }

    public function test_concurrent_school_failures_respect_lock_threshold(): void
    {
        $this->assertConcurrentFailures('school', 4);
    }

    public function test_concurrent_platform_failures_respect_lock_threshold(): void
    {
        $this->assertConcurrentFailures('platform', 4);
    }

    public function test_stale_school_success_cannot_clear_new_lock(): void
    {
        $this->assertStaleSuccessfulAuthenticationRejected('school', 'lock');
    }

    public function test_stale_platform_success_cannot_clear_new_lock(): void
    {
        $this->assertStaleSuccessfulAuthenticationRejected('platform', 'lock');
    }

    public function test_stale_school_success_rejects_changed_password(): void
    {
        $this->assertStaleSuccessfulAuthenticationRejected('school', 'password');
    }

    public function test_stale_platform_success_rejects_changed_password(): void
    {
        $this->assertStaleSuccessfulAuthenticationRejected('platform', 'password');
    }

    public function test_stale_school_success_rejects_changed_generation(): void
    {
        $this->assertStaleSuccessfulAuthenticationRejected('school', 'generation');
    }

    public function test_stale_platform_success_rejects_changed_generation(): void
    {
        $this->assertStaleSuccessfulAuthenticationRejected('platform', 'generation');
    }

    public function test_stale_school_success_rejects_suspended_account(): void
    {
        $this->assertStaleSuccessfulAuthenticationRejected('school', 'suspension');
    }

    public function test_stale_platform_success_rejects_suspended_account(): void
    {
        $this->assertStaleSuccessfulAuthenticationRejected('platform', 'suspension');
    }

    public function test_stale_school_success_rejects_deleted_account(): void
    {
        $this->assertStaleSuccessfulAuthenticationRejected('school', 'deletion');
    }

    public function test_stale_platform_success_rejects_deleted_account(): void
    {
        $this->assertStaleSuccessfulAuthenticationRejected('platform', 'deletion');
    }

    public function test_ul08_failure_before_unlock(): void
    {
        $this->assertUl08Order('failure', 'unlock');
    }

    public function test_ul08_unlock_before_failure(): void
    {
        $this->assertUl08Order('unlock', 'failure');
    }

    public function test_ul08_success_before_unlock(): void
    {
        $this->assertUl08Order('success', 'unlock');
    }

    public function test_ul08_unlock_before_success(): void
    {
        $this->assertUl08Order('unlock', 'success');
    }

    public function test_ul09_permission_unlock_first(): void
    {
        $this->assertUl09Barrier('permission', true);
    }

    public function test_ul09_permission_writer_first(): void
    {
        $this->assertUl09Barrier('permission', false);
    }

    public function test_ul09_secondary_role_unlock_first(): void
    {
        $this->assertUl09Barrier('secondary_role', true);
    }

    public function test_ul09_secondary_role_writer_first(): void
    {
        $this->assertUl09Barrier('secondary_role', false);
    }

    public function test_ul09_primary_role_unlock_first(): void
    {
        $this->assertUl09Barrier('primary_role', true);
    }

    public function test_ul09_primary_role_writer_first(): void
    {
        $this->assertUl09Barrier('primary_role', false);
    }

    public function test_ul09_role_active_unlock_first(): void
    {
        $this->assertUl09Barrier('role_active', true);
    }

    public function test_ul09_role_active_writer_first(): void
    {
        $this->assertUl09Barrier('role_active', false);
    }

    public function test_ul09_role_name_unlock_first(): void
    {
        $this->assertUl09Barrier('role_name', true);
    }

    public function test_ul09_role_name_writer_first(): void
    {
        $this->assertUl09Barrier('role_name', false);
    }

    public function test_ul09_school_unlock_first(): void
    {
        $this->assertUl09Barrier('school', true);
    }

    public function test_ul09_school_writer_first(): void
    {
        $this->assertUl09Barrier('school', false);
    }

    public function test_ul09b_committed_permission_revocation(): void
    {
        $this->assertUl09bCommittedRevocation('permission');
    }

    public function test_ul09b_committed_secondary_role_removal(): void
    {
        $this->assertUl09bCommittedRevocation('secondary_role');
    }

    public function test_ul09b_committed_primary_role_reassignment(): void
    {
        $this->assertUl09bCommittedRevocation('primary_role');
    }

    public function test_ul09b_committed_role_deactivation(): void
    {
        $this->assertUl09bCommittedRevocation('role_active');
    }

    public function test_ul09b_committed_role_renaming(): void
    {
        $this->assertUl09bCommittedRevocation('role_name');
    }

    public function test_ul09b_committed_school_deactivation(): void
    {
        $this->assertUl09bCommittedRevocation('school');
    }

    private function assertUl09bCommittedRevocation(string $mode): void
    {
        $target = $this->createFixture('school', 5);

        $this->assertTrue($target->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save());

        $target->refresh();

        $this->assertSame(5, (int) $target->failed_login_attempts);
        $this->assertTrue($target->account_locked_until->isFuture());

        $primary = DB::connection();
        $schoolId = $target->school_id;
        $actorId = (string) Str::uuid();
        $primaryRoleId = (string) Str::uuid();
        $secondaryRoleId = (string) Str::uuid();

        $alias = 'ul09b_'.Str::lower(Str::random(12));

        config([
            'database.connections.'.$alias => config('database.connections.pgsql'),
        ]);

        $writer = DB::connection($alias);

        try {
            $this->assertSame(0, $primary->transactionLevel());
            $this->assertSame(0, $writer->transactionLevel());
            $this->assertSame('pgsql', $writer->getDriverName());
            $this->assertSame(
                'shuleos_assessment_fk_test',
                $writer->selectOne('select current_database() as db')->db
            );

            $this->assertNotSame(
                $primary->getPdo(),
                $writer->getPdo()
            );

            $this->assertNotSame(
                $primary->selectOne('select pg_backend_pid() as pid')->pid,
                $writer->selectOne('select pg_backend_pid() as pid')->pid
            );

            $permissions = $primary->table('permissions')
                ->whereIn('permission_name', [
                    'access_administrator_portal',
                    'view_school_users',
                    'unlock_school_users',
                ])
                ->pluck('id', 'permission_name');

            $this->assertCount(3, $permissions);

            $this->assertSame(0, $primary->table('roles')
                ->whereIn('role_name', ['aDmInIsTrAtOr', 'dIrEcToR'])->count());

            $primary->transaction(function () use (
                $primary,
                $schoolId,
                $actorId,
                $primaryRoleId,
                $secondaryRoleId,
                $permissions,
                $mode
            ): void {
                $this->assertTrue($primary->table('roles')->insert([
                    [
                        'id' => $primaryRoleId,
                        'role_name' => 'aDmInIsTrAtOr',
                        'school_id' => $schoolId,
                        'system_role' => false,
                        'active' => true,
                    ],
                    [
                        'id' => $secondaryRoleId,
                        'role_name' => 'dIrEcToR',
                        'school_id' => $schoolId,
                        'system_role' => false,
                        'active' => true,
                    ],
                ]));

                foreach ([
                    'access_administrator_portal',
                    'view_school_users',
                ] as $permission) {
                    $this->assertTrue(
                        $primary->table('role_permissions')->insert([
                            'role_id' => $primaryRoleId,
                            'permission_id' => $permissions[$permission],
                        ])
                    );
                }

                $grantRoleId = $mode === 'secondary_role'
                    ? $secondaryRoleId
                    : $primaryRoleId;

                $this->assertTrue(
                    $primary->table('role_permissions')->insert([
                        'role_id' => $grantRoleId,
                        'permission_id' => $permissions['unlock_school_users'],
                    ])
                );

                $actor = User::create([
                    'id' => $actorId,
                    'school_id' => $schoolId,
                    'role_id' => $primaryRoleId,
                    'username' => 'ul09b-'.Str::lower(Str::random(12)),
                    'email' => $actorId.'@example.test',
                    'password_hash' => Hash::make(Str::random(40)),
                    'first_name' => 'UL09B',
                    'last_name' => 'Administrator',
                    'active' => true,
                    'first_login' => false,
                    'auth_generation' => 1,
                    'is_deleted' => false,
                ]);

                $this->assertTrue($actor->exists);

                if ($mode === 'secondary_role') {
                    $this->assertTrue(
                        $primary->table('user_roles')->insert([
                            'user_id' => $actorId,
                            'role_id' => $secondaryRoleId,
                        ])
                    );
                }
            });

            $actor = User::query()->findOrFail($actorId);
            $access = app(AdministratorPortalAccessService::class);
            $service = app(AdministratorUserService::class);

            $this->assertFalse($access->scope($actor)['platform']);
            $this->assertTrue($access->has($actor, 'unlock_school_users'));
            $access->require($actor, 'unlock_school_users');

            $this->assertSame(
                $target->id,
                $access->user($actor, $target->id)->id
            );

            if ($mode === 'secondary_role') {
                $this->assertSame(
                    0,
                    $primary->table('role_permissions')
                        ->where('role_id', $primaryRoleId)
                        ->where('permission_id', $permissions['unlock_school_users'])
                        ->count()
                );

                $this->assertSame(
                    1,
                    $primary->table('user_roles')
                        ->where('user_id', $actorId)
                        ->where('role_id', $secondaryRoleId)
                        ->count()
                );

                $this->assertSame(
                    1,
                    $primary->table('role_permissions')
                        ->where('role_id', $secondaryRoleId)
                        ->where('permission_id', $permissions['unlock_school_users'])
                        ->count()
                );
            }

            $before = (array) $primary->table('users')
                ->where('id', $target->id)->first();

            $auditQuery = $primary->table('audit_logs')
                ->where('record_id', $target->id);

            $auditCount = (clone $auditQuery)->count();

            $this->assertSame(
                0,
                (clone $auditQuery)
                    ->where('action', 'administrator_user_unlock')
                    ->count()
            );

            $writer->beginTransaction();
            $writer->statement("SET LOCAL lock_timeout = '2s'");
            $writer->statement("SET LOCAL statement_timeout = '5s'");

            $renamedRole = 'UL09B '.Str::uuid();

            $affected = match ($mode) {
                'permission' => $writer->table('role_permissions')
                    ->where('role_id', $primaryRoleId)
                    ->where('permission_id', $permissions['unlock_school_users'])
                    ->delete(),

                'secondary_role' => $writer->table('user_roles')
                    ->where('user_id', $actorId)
                    ->where('role_id', $secondaryRoleId)
                    ->delete(),

                'primary_role' => $writer->table('users')
                    ->where('id', $actorId)
                    ->where('school_id', $schoolId)
                    ->update(['role_id' => $target->role_id]),

                'role_active' => $writer->table('roles')
                    ->where('id', $primaryRoleId)
                    ->where('school_id', $schoolId)
                    ->update(['active' => false]),

                'role_name' => $writer->table('roles')
                    ->where('id', $primaryRoleId)
                    ->where('school_id', $schoolId)
                    ->update(['role_name' => $renamedRole]),

                'school' => $writer->table('schools')
                    ->where('id', $schoolId)
                    ->update(['active' => false]),
            };

            $this->assertSame(1, $affected);

            // The uncommitted revocation must not yet be visible.
            $access->require($actor, 'unlock_school_users');

            $writer->commit();

            $this->assertSame(0, $writer->transactionLevel());
            $this->assertSame(0, $primary->transactionLevel());

            // Verify the committed mutation from the other session.
            match ($mode) {
                'permission' => $this->assertSame(
                    0,
                    $primary->table('role_permissions')
                        ->where('role_id', $primaryRoleId)
                        ->where('permission_id', $permissions['unlock_school_users'])
                        ->count()
                ),

                'secondary_role' => $this->assertSame(
                    0,
                    $primary->table('user_roles')
                        ->where('user_id', $actorId)
                        ->where('role_id', $secondaryRoleId)
                        ->count()
                ),

                'primary_role' => $this->assertSame(
                    $target->role_id,
                    $primary->table('users')
                        ->where('id', $actorId)->value('role_id')
                ),

                'role_active' => $this->assertFalse(
                    (bool) $primary->table('roles')
                        ->where('id', $primaryRoleId)->value('active')
                ),

                'role_name' => $this->assertSame(
                    $renamedRole,
                    $primary->table('roles')
                        ->where('id', $primaryRoleId)->value('role_name')
                ),

                'school' => $this->assertFalse(
                    (bool) $primary->table('schools')
                        ->where('id', $schoolId)->value('active')
                ),
            };

            // Deliberately reuse the previously authorized actor object.
            // Authorization must be resolved against current database state.
            try {
                $service->action($actor, $target->id, 'unlock');

                $this->fail(
                    'Unlock succeeded after committed authorization revocation.'
                );
            } catch (AuthorizationException $e) {
                $this->assertNotEmpty($e->getMessage());
            }

            $this->assertSame(0, $primary->transactionLevel());

            $this->assertSame(
                $before,
                (array) $primary->table('users')
                    ->where('id', $target->id)->first()
            );

            $this->assertSame(
                $auditCount,
                (clone $auditQuery)->count()
            );

            $this->assertSame(
                0,
                (clone $auditQuery)
                    ->where('action', 'administrator_user_unlock')
                    ->count()
            );
        } finally {
            while ($writer->transactionLevel() > 0) {
                $writer->rollBack();
            }

            while ($primary->transactionLevel() > 0) {
                $primary->rollBack();
            }

            DB::purge($alias);
            config(['database.connections.'.$alias => null]);

            // Delete only the exact UUIDs owned by this test.
            $primary->transaction(function () use (
                $primary,
                $actorId,
                $primaryRoleId,
                $secondaryRoleId,
                $schoolId
            ): void {
                $primary->table('audit_logs')
                    ->where('user_id', $actorId)->delete();

                $primary->table('authentication_sessions')
                    ->where('user_id', $actorId)->delete();

                $primary->table('authentication_challenges')
                    ->where('user_id', $actorId)->delete();

                $primary->table('user_roles')
                    ->where('user_id', $actorId)->delete();

                $primary->table('users')
                    ->where('id', $actorId)
                    ->where('school_id', $schoolId)->delete();

                $primary->table('role_permissions')
                    ->whereIn('role_id', [
                        $primaryRoleId,
                        $secondaryRoleId,
                    ])->delete();

                $primary->table('roles')
                    ->whereIn('id', [
                        $primaryRoleId,
                        $secondaryRoleId,
                    ])
                    ->where('school_id', $schoolId)
                    ->where('system_role', false)->delete();
            });

            $this->assertSame(
                0,
                $primary->table('users')
                    ->where('id', $actorId)->count()
            );

            $this->assertSame(
                0,
                $primary->table('roles')
                    ->whereIn('id', [
                        $primaryRoleId,
                        $secondaryRoleId,
                    ])->count()
            );

            $this->assertSame(
                0,
                $primary->table('role_permissions')
                    ->whereIn('role_id', [
                        $primaryRoleId,
                        $secondaryRoleId,
                    ])->count()
            );
        }
    }

    private function assertUl09Barrier(string $mode, bool $unlockFirst): void
    {
        $target = $this->createFixture('school', 4);
        $role = DB::table('roles')->where('role_name', 'School Admin')
            ->whereNull('school_id')->where('system_role', true)->where('active', true)->first();
        $this->assertNotNull($role);
        $this->assertSame(3, DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $role->id)
            ->whereIn('permissions.permission_name', ['access_administrator_portal', 'view_school_users', 'unlock_school_users'])
            ->distinct()->count('permissions.id'));
        $this->ul08ActorId = (string) Str::uuid();
        $actor = User::create([
            'id' => $this->ul08ActorId,
            'school_id' => $target->school_id,
            'role_id' => $role->id,
            'username' => 'ul08-admin-'.Str::lower(Str::random(12)),
            'email' => $this->ul08ActorId.'@example.test',
            'password_hash' => Hash::make(Str::random(40)),
            'first_name' => 'UL08',
            'last_name' => 'Administrator',
            'active' => true,
            'first_login' => false,
            'auth_generation' => 1,
            'is_deleted' => false,
        ]);
        $access = app(AdministratorPortalAccessService::class);
        $this->assertFalse($access->scope($actor)['platform']);
        $access->require($actor, 'unlock_school_users');
        $this->assertSame($target->id, $access->user($actor, $target->id)->id);
        $primary = DB::connection();
        $alias = 'ul09_'.Str::lower(Str::random(12));
        config(['database.connections.'.$alias => config('database.connections.pgsql')]);
        $secondary = DB::connection($alias);
        try {
            $this->assertNotSame($primary->getPdo(), $secondary->getPdo());
            $this->assertSame('shuleos_assessment_fk_test', $secondary->selectOne('select current_database() as db')->db);
            $this->assertNotSame($primary->selectOne('select pg_backend_pid() as pid')->pid, $secondary->selectOne('select pg_backend_pid() as pid')->pid);
            $this->assertSame(0, $primary->transactionLevel());
            $this->assertSame(0, $secondary->transactionLevel());
            $permission = $primary->table('permissions')->where('permission_name', 'unlock_school_users')->value('id');
            $this->assertNotNull($permission);
            $mutate = static function () use ($secondary, $mode, $actor, $target, $role, $permission): int {
                return match ($mode) {
                    'permission' => $secondary->table('role_permissions')->where('role_id', $role->id)->where('permission_id', $permission)->delete(),
                    'secondary_role' => $secondary->table('user_roles')->where('user_id', $actor->id)->delete(),
                    'primary_role' => $secondary->table('users')->where('id', $actor->id)->update(['role_id' => $target->role_id]),
                    'role_active' => $secondary->table('roles')->where('id', $role->id)->update(['active' => false]),
                    'role_name' => $secondary->table('roles')->where('id', $role->id)->update(['role_name' => 'UL09 '.Str::uuid()]),
                    'school' => $secondary->table('schools')->where('id', $target->school_id)->update(['active' => false]),
                };
            };
            $before = (array) $primary->table('users')->where('id', $target->id)->first();
            $auditCount = $primary->table('audit_logs')->where('record_id', $target->id)->count();
            $primary->beginTransaction();
            $secondary->beginTransaction();
            $primary->statement("SET LOCAL lock_timeout = '750ms'");
            $secondary->statement("SET LOCAL lock_timeout = '750ms'");
            $service = app(AdministratorUserService::class);
            if ($unlockFirst) {
                $this->assertSame($target->id, $service->action($actor, $target->id, 'unlock')->id);
                try {
                    $mutate();
                    $this->fail('Authorization writer bypassed unlock barrier.');
                } catch (QueryException $e) {
                    $this->assertSame('55P03', (string) $e->getCode());
                }
                $secondary->rollBack();
                $primary->commit();
                $this->assertSame(0, (int) $target->fresh()->failed_login_attempts);
                $this->assertNull($target->fresh()->account_locked_until);
                $this->assertSame($auditCount + 1, $primary->table('audit_logs')->where('record_id', $target->id)->count());
            } else {
                $affected = $mutate();
                $this->assertSame($mode === 'secondary_role' ? 0 : 1, $affected);
                try {
                    $service->action($actor, $target->id, 'unlock');
                    $this->fail('Unlock bypassed authorization writer.');
                } catch (QueryException $e) {
                    $this->assertSame('55P03', (string) $e->getCode());
                }
                $primary->rollBack();
                $secondary->rollBack();
                $this->assertSame($before, (array) $primary->table('users')->where('id', $target->id)->first());
                $this->assertSame($auditCount, $primary->table('audit_logs')->where('record_id', $target->id)->count());
            }
        } finally {
            while ($primary->transactionLevel() > 0) {
                $primary->rollBack();
            }
            while ($secondary->transactionLevel() > 0) {
                $secondary->rollBack();
            }
            DB::purge($alias);
            config(['database.connections.'.$alias => null]);
        }
    }

    private function assertUl08Order(string $first, string $second): void
    {
        $target = $this->createFixture('school', 4);
        $role = DB::table('roles')->where('role_name', 'School Admin')
            ->whereNull('school_id')->where('system_role', true)->where('active', true)->first();
        $this->assertNotNull($role);
        $this->assertSame(3, DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $role->id)
            ->whereIn('permissions.permission_name', ['access_administrator_portal', 'view_school_users', 'unlock_school_users'])
            ->distinct()->count('permissions.id'));
        $this->ul08ActorId = (string) Str::uuid();
        $actor = User::create([
            'id' => $this->ul08ActorId,
            'school_id' => $target->school_id,
            'role_id' => $role->id,
            'username' => 'ul08-admin-'.Str::lower(Str::random(12)),
            'email' => $this->ul08ActorId.'@example.test',
            'password_hash' => Hash::make(Str::random(40)),
            'first_name' => 'UL08',
            'last_name' => 'Administrator',
            'active' => true,
            'first_login' => false,
            'auth_generation' => 1,
            'is_deleted' => false,
        ]);
        $access = app(AdministratorPortalAccessService::class);
        $this->assertFalse($access->scope($actor)['platform']);
        $access->require($actor, 'unlock_school_users');
        $this->assertSame($target->id, $access->user($actor, $target->id)->id);
        $before = (array) DB::table('users')->where('id', $target->id)->first();
        $request = fn (string $operation): array => [
            'scope' => 'ul08',
            'operation' => $operation,
            'target_id' => $target->id,
            'actor_id' => $actor->id,
            'password' => $operation === 'success' ? 'Correct#Concurrency99' : 'Incorrect#Concurrency99',
        ];
        $result = (new AuthenticationConcurrencyRunner)->run($target->id, [$request($first), $request($second)], null, true);
        $this->assertTrue($result['contention_verified']);
        $this->assertCount(3, array_unique([$result['parent_pid'], ...$result['worker_pids']]));
        $this->assertSame($first, $result['first_applied']['operation']);
        $this->assertSame($first, $result['responses'][0]['operation']);
        $this->assertSame($second, $result['responses'][1]['operation']);
        $this->assertSame($first === 'failure' ? 5 : 0, $result['first_applied']['attempts']);
        if ($first === 'failure') {
            $this->assertNotNull($result['first_applied']['locked_until']);
        } else {
            $this->assertNull($result['first_applied']['locked_until']);
        }
        $after = (array) DB::table('users')->where('id', $target->id)->first();
        $this->assertSame($second === 'failure' ? 1 : 0, (int) $after['failed_login_attempts']);
        $this->assertNull($after['account_locked_until']);
        $this->assertSame($second === 'failure' ? 1 : 0, $result['responses'][1]['attempts']);
        if (in_array('success', [$first, $second], true)) {
            $this->assertNotNull($after['last_login']);
            $this->assertSame($before['last_failed_login'], $after['last_failed_login']);
        } else {
            $this->assertNotSame($before['last_failed_login'], $after['last_failed_login']);
            $this->assertSame($before['last_login'], $after['last_login']);
        }
        $allowed = array_flip(['failed_login_attempts', 'account_locked_until', 'last_login', 'last_failed_login', 'updated_at']);
        $this->assertSame(array_diff_key($before, $allowed), array_diff_key($after, $allowed));
        $audits = DB::table('audit_logs')->where('action', 'administrator_user_unlock')->where('record_id', $target->id)->get();
        $this->assertCount(1, $audits);
        $audit = $audits->first();
        $this->assertSame($actor->id, $audit->user_id);
        $this->assertSame($target->school_id, $audit->school_id);
        $old = json_decode($audit->old_values, true, 512, JSON_THROW_ON_ERROR);
        $new = json_decode($audit->new_values, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($first === 'failure' ? 5 : ($first === 'success' ? 0 : 4), $old['failed_login_attempts']);
        $this->assertSame(0, $new['failed_login_attempts']);
        $this->assertNull($new['account_locked_until']);
    }

    private function assertStaleSuccessfulAuthenticationRejected(
        string $scope,
        string $mutation
    ): void {
        $user = $this->createFixture($scope, 4);

        $request = [
            'scope' => $scope,
            'identifier' => $scope === 'school'
                ? $user->username
                : $user->email,
            'password' => 'Correct#Concurrency99',
        ];

        $expectedState = null;

        $securityColumns = [
            'failed_login_attempts',
            'account_locked_until',
            'last_failed_login',
            'last_login',
            'password_hash',
            'auth_generation',
            'active',
            'suspended_at',
            'is_deleted',
        ];

        $result = (new AuthenticationConcurrencyRunner)->run(
            $user->id,
            [$request, $request],
            function () use (
                $user,
                $mutation,
                $securityColumns,
                &$expectedState
            ): void {
                $changes = match ($mutation) {
                    'lock' => [
                        'failed_login_attempts' => 5,
                        'last_failed_login' => now(),
                        'account_locked_until' => now()->addMinutes(15),
                    ],
                    'password' => [
                        'password_hash' => Hash::make('Rotated#Concurrency99'),
                    ],
                    'generation' => [
                        'auth_generation' => (int) $user->auth_generation + 1,
                    ],
                    'suspension' => [
                        'suspended_at' => now(),
                    ],
                    'deletion' => [
                        'is_deleted' => true,
                    ],
                    default => throw new RuntimeException(
                        'Unknown authentication mutation.'
                    ),
                };

                $affected = DB::table('users')
                    ->where('id', $user->id)
                    ->update($changes);

                $this->assertSame(1, $affected);

                $expectedState = (array) DB::table('users')
                    ->where('id', $user->id)
                    ->first($securityColumns);
            }
        );

        $this->assertTrue($result['contention_verified']);

        $this->assertCount(
            3,
            array_unique([
                $result['parent_pid'],
                ...$result['worker_pids'],
            ])
        );

        $this->assertCount(2, $result['responses']);
        $this->assertNotNull($expectedState);

        $actualState = (array) DB::table('users')
            ->where('id', $user->id)
            ->first($securityColumns);

        $this->assertSame(
            $expectedState,
            $actualState,
            'Stale authentication must not overwrite committed security state.'
        );

        $this->assertSame(
            0,
            DB::table('authentication_challenges')
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->count(),
            'Rejected stale authentication must not create an unfinished challenge.'
        );

        $this->assertSame(
            0,
            DB::table('authentication_sessions')
                ->where('user_id', $user->id)
                ->count(),
            'Rejected stale authentication must not create a session.'
        );

        foreach ($result['responses'] as $response) {
            $this->assertSame(
                401,
                $response['status'],
                'Stale successful password verification must be rejected.'
            );

            $this->assertFalse($response['success']);
            $this->assertFalse($response['token_present']);
        }
    }

    private function assertConcurrentFailures(
        string $scope,
        int $initialAttempts
    ): void {
        $user = $this->createFixture($scope, $initialAttempts);

        $request = [
            'scope' => $scope,
            'identifier' => $scope === 'school'
                ? $user->username
                : $user->email,
            'password' => 'Incorrect#Concurrency99',
        ];

        $startedAt = now();

        $result = (new AuthenticationConcurrencyRunner)->run(
            $user->id,
            [$request, $request]
        );

        $this->assertTrue($result['contention_verified']);

        $this->assertCount(
            3,
            array_unique([
                $result['parent_pid'],
                ...$result['worker_pids'],
            ])
        );

        $this->assertCount(2, $result['responses']);

        foreach ($result['responses'] as $response) {
            $this->assertSame(401, $response['status']);
            $this->assertFalse($response['success']);
            $this->assertFalse($response['token_present']);
        }

        $this->assertSame(2, DB::table('audit_logs')
            ->where('module', 'Authentication')
            ->where('user_id', $user->id)
            ->where('school_id', $user->school_id)
            ->where('action', $scope === 'school' ? 'authentication_login_failed' : 'platform_authentication_password_failed')
            ->count());

        $user->refresh();

        $this->assertSame(
            5,
            (int) $user->failed_login_attempts,
            'Concurrent authentication requests must not lose failures or exceed the lock threshold.'
        );

        $this->assertNotNull($user->account_locked_until);

        $this->assertTrue(
            $user->account_locked_until->isFuture(),
            'The account must be actively locked.'
        );

        $this->assertTrue(
            $user->account_locked_until->betweenIncluded(
                $startedAt->copy()->addMinutes(15)->subSecond(),
                now()->addMinutes(15)->addSecond()
            ),
            'The account lock must follow the fifteen-minute policy.'
        );

        $this->assertNotNull($user->last_failed_login);
    }

    private function createFixture(
        string $scope,
        int $initialAttempts
    ): User {
        $suffix = Str::lower(Str::random(12));

        $roleName = $scope === 'school'
            ? 'Teacher'
            : 'Platform Owner';

        $roleId = DB::table('roles')
            ->where('role_name', $roleName)
            ->whereNull('school_id')
            ->where('system_role', true)
            ->where('active', true)
            ->value('id');

        if (! $roleId) {
            throw new RuntimeException(
                'Required migrated role missing: '.$roleName
            );
        }

        if ($scope === 'school') {
            $this->fixtureSchoolId = (string) Str::uuid();

            DB::table('schools')->insert([
                'id' => $this->fixtureSchoolId,
                'school_name' => 'Authentication Concurrency '.$suffix,
                'school_code' => 'AC-'.$suffix,
                'short_name' => 'Auth Race',
                'active' => true,
                'is_deleted' => false,
                'lifecycle_state' => 'active',
                'timezone' => 'Africa/Nairobi',
                'locale' => 'en',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->fixtureUserId = (string) Str::uuid();

        $user = User::create([
            'id' => $this->fixtureUserId,
            'school_id' => $this->fixtureSchoolId,
            'role_id' => $roleId,
            'username' => 'auth-race-'.$suffix,
            'email' => 'auth-race-'.$suffix.'@example.test',
            'password_hash' => Hash::make('Correct#Concurrency99'),
            'first_name' => 'Authentication',
            'last_name' => 'Concurrency',
            'active' => true,
            'first_login' => false,
            'auth_generation' => 1,
            'is_deleted' => false,
        ]);

        $user->forceFill([
            'failed_login_attempts' => $initialAttempts,
            'last_failed_login' => now()->subMinute(),
            'account_locked_until' => null,
        ])->save();

        return $user->fresh();
    }
}

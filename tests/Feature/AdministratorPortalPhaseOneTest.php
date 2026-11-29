<?php

namespace Tests\Feature;

use App\Http\Resources\AdministratorSafeResource;
use App\Models\AuthenticationChallenge;
use App\Models\User;
use App\Services\Administrator\AdministratorAuditService;
use App\Services\Administrator\AdministratorOperationsService;
use App\Services\Administrator\AdministratorPortalAccessService;
use App\Services\Administrator\AdministratorPortalService;
use App\Services\Administrator\AdministratorRolePermissionService;
use App\Services\Administrator\AdministratorUserService;
use App\Services\Administrator\SchoolLifecycleAdministrationService;
use App\Services\Auth\AccountLockoutService;
use App\Services\Auth\AuthContextService;
use App\Services\Auth\AuthenticationCredentialBindingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AssertsAdministratorAuditAtomicity;
use Tests\Support\Auth\AuthenticatesPlatformSessions;
use Tests\Support\SchoolBusinessTestDatabase;
use Tests\TestCase;

class AdministratorPortalPhaseOneTest extends TestCase
{
    use AssertsAdministratorAuditAtomicity;
    use AuthenticatesPlatformSessions;
    use DatabaseTransactions;

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => str_repeat('school-delegation-test-', 3)]);
        foreach (['school', 'other_school', 'school_role', 'platform_role', 'teacher_role', 'admin', 'other_admin', 'platform', 'teacher'] as $key) {
            $this->ids[$key] = (string) Str::uuid();
        }
        DB::table('schools')->insert([
            ['id' => $this->ids['school'], 'school_name' => 'Administrator School', 'school_code' => 'ADMIN-1', 'active' => true, 'lifecycle_state' => 'active', 'is_deleted' => false, 'created_at' => now(), 'updated_at' => now()],
            ['id' => $this->ids['other_school'], 'school_name' => 'Other School', 'school_code' => 'ADMIN-2', 'active' => true, 'lifecycle_state' => 'active', 'is_deleted' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
        foreach ([
            'school_role' => 'School Admin',
            'platform_role' => 'Platform Super Administrator',
            'teacher_role' => 'Teacher',
        ] as $key => $roleName) {
            $roleId = DB::table('roles')
                ->where('role_name', $roleName)
                ->value('id');

            if (! $roleId) {
                $roleId = (string) Str::uuid();

                DB::table('roles')->insert([
                    'id' => $roleId,
                    'role_name' => $roleName,
                    'school_id' => null,
                    'system_role' => true,
                    'active' => true,
                    'created_at' => now(),
                ]);
            }

            $this->ids[$key] = $roleId;
        }
        $this->makeUser('admin', 'school', 'school_role');
        $this->makeUser('other_admin', 'other_school', 'school_role');
        $this->makeUser('platform', null, 'platform_role');
        $this->makeUser('teacher', 'school', 'teacher_role');
        $this->grant('school_role', ['access_administrator_portal', 'view_school_users', 'create_school_users', 'update_school_users', 'view_roles_and_permissions', 'manage_school_roles', 'assign_school_permissions', 'revoke_school_user_sessions', 'revoke_school_user_devices']);
        $this->grant('platform_role', ['access_administrator_portal', 'access_platform_administration', 'manage_school_lifecycle', 'view_platform_dashboard']);
    }

    public function test_administrator_access_strictly_separates_school_and_platform_scope(): void
    {
        $access = app(AdministratorPortalAccessService::class);
        $this->assertFalse($access->scope($this->user('admin'))['platform']);
        $this->assertTrue($access->scope($this->user('platform'))['platform']);
        $this->expectException(AuthorizationException::class);
        $access->scope($this->user('teacher'));
    }

    #[TestWith(['profile'])]
    #[TestWith(['activate'])]
    #[TestWith(['force-password-reset'])]
    #[TestWith(['revoke-sessions'])]
    #[TestWith(['revoke-devices'])]
    #[TestWith(['single-device'])]
    #[TestWith(['create-role'])]
    #[TestWith(['rename-role'])]
    public function test_auth011_administrator_account_and_access_mutations_are_atomic(string $operation): void
    {
        SchoolBusinessTestDatabase::assertIsolated();
        $this->grant('school_role', ['activate_school_users', 'force_school_user_password_reset', 'revoke_school_devices']);
        $actor = $this->user('admin');
        $user = $this->user('teacher');
        $users = app(AdministratorUserService::class);
        $roles = app(AdministratorRolePermissionService::class);
        $name = 'Auth011 '.Str::random(12);

        if ($operation === 'activate') {
            $user->update(['active' => false]);
        }
        if (in_array($operation, ['revoke-devices', 'single-device'], true)) {
            $deviceId = (string) Str::uuid();
            $values = [
                'id' => $deviceId, 'school_id' => $user->school_id, 'user_id' => $user->id,
                'device_identifier_hash' => hash('sha256', $deviceId), 'platform' => 'android',
                'push_enabled' => true, 'push_token_encrypted' => 'synthetic-ciphertext',
                'last_seen_at' => now(),
            ];
            DB::table('teacher_portal_devices')->insert($values);
            if ($operation === 'revoke-devices') {
                DB::table('parent_portal_devices')->insert($values);
            }
            $this->assertAdministratorAuditAtomicity(
                'teacher_portal_devices',
                $operation === 'single-device' ? 'administrator_device_revoked' : 'administrator_user_revoke-devices',
                $actor->id,
                fn () => $operation === 'single-device'
                    ? app(AdministratorOperationsService::class)->revokeDevice($actor, $deviceId)
                    : $users->action($actor, $user->id, $operation),
                fn () => json_encode([
                    DB::table('teacher_portal_devices')->where('id', $deviceId)->first(),
                    DB::table('parent_portal_devices')->where('id', $deviceId)->first(),
                ], JSON_THROW_ON_ERROR),
            );

            return;
        }
        if (in_array($operation, ['create-role', 'rename-role'], true)) {
            $role = $operation === 'rename-role' ? $roles->create($actor, 'Before '.$name) : null;
            $this->assertAdministratorAuditAtomicity(
                'roles', $role ? 'administrator_role_updated' : 'administrator_role_created', $actor->id,
                fn () => $role ? $roles->update($actor, $role->id, $name) : $roles->create($actor, $name),
                fn () => DB::table('roles')->where('role_name', $name)->where('school_id', $actor->school_id)->value('id'),
            );

            return;
        }

        $this->assertAdministratorAuditAtomicity(
            'users', $operation === 'profile' ? 'administrator_user_updated' : 'administrator_user_'.$operation,
            $actor->id,
            fn () => $operation === 'profile' ? $users->update($actor, $user->id, ['first_name' => $name]) : $users->action($actor, $user->id, $operation),
            fn () => json_encode(DB::table('users')->where('id', $user->id)->first(), JSON_THROW_ON_ERROR),
        );
    }

    public function test_auth011_suppressed_mandatory_audit_insert_rolls_back_session_revocation(): void
    {
        SchoolBusinessTestDatabase::assertIsolated();
        $actor = $this->user('admin');
        $user = $this->user('teacher');
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION pg_temp.auth011_suppress_audit() RETURNS trigger LANGUAGE plpgsql AS $function$
            BEGIN
                IF NEW.action = 'administrator_user_revoke-sessions' THEN
                    RETURN NULL;
                END IF;
                RETURN NEW;
            END;
            $function$;
            CREATE TRIGGER auth011_suppress_audit BEFORE INSERT ON public.audit_logs
            FOR EACH ROW EXECUTE FUNCTION pg_temp.auth011_suppress_audit();
            SQL);

        try {
            app(AdministratorUserService::class)->action($actor, $user->id, 'revoke-sessions');
            $this->fail('A suppressed audit insert did not abort session revocation.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Administrator audit insertion failed.', $exception->getMessage());
        }

        $this->assertSame($user->auth_generation, $user->fresh()->auth_generation);
        $this->assertDatabaseMissing('audit_logs', ['record_id' => $user->id, 'action' => 'administrator_user_revoke-sessions']);
    }

    public function test_auth009_security_and_audit_use_tenant_scoped_outcomes_and_time_windows(): void
    {
        SchoolBusinessTestDatabase::assertIsolated();
        $this->grant('school_role', ['view_admin_security', 'view_admin_audit']);
        $this->freezeTime();
        $this->withToken($this->batchBSchoolToken('admin'));
        $school = $this->ids['school'];
        $other = $this->ids['other_school'];
        $failed = 'authentication_login_failed';
        $events = [
            [$school, $failed, now()->subHours(2), 'Authentication'],
            [$school, $failed, now()->subHours(24), 'Authentication'],
            [$school, $failed, now()->subHours(24)->subSecond(), 'Authentication'],
            [$school, $failed, now()->addMinute(), 'Authentication'],
            [$school, $failed, now(), 'Other Module'],
            [$school, 'authentication_login_access_unavailable', now()->subHour(), 'Authentication'],
            [$school, 'authentication_temporary_password_expired', now()->subHour(), 'Authentication'],
            [$school, 'authentication_first_login_activation_delivery_failed', now()->subHour(), 'Authentication'],
            [$school, 'authentication_first_login_activation_required', now()->subHour(), 'Authentication'],
            [$other, $failed, now()->subMinute(), 'Authentication'],
            [null, $failed, now()->subMinute(), 'Authentication'],
        ];
        $ids = [];
        foreach ($events as [$tenant, $action, $createdAt, $module]) {
            $ids[] = $id = (string) Str::uuid();
            DB::table('audit_logs')->insert([
                'id' => $id, 'school_id' => $tenant, 'module' => $module, 'action' => $action,
                'table_name' => 'users', 'description' => 'Synthetic audit event', 'created_at' => $createdAt,
            ]);
        }
        $this->user('teacher')->forceFill(['first_login' => true, 'failed_login_attempts' => 99, 'last_failed_login' => now()])->saveOrFail();
        $this->user('other_admin')->forceFill(['account_locked_until' => now()->addHour(), 'force_password_reset_at' => now()])->saveOrFail();
        $query = '?school_id='.$other;
        $this->getJson('/api/admin/security/summary'.$query)->assertOk()
            ->assertJsonPath('data.failed_attempts_24h', 5)
            ->assertJsonPath('data.locked_users', 0)
            ->assertJsonPath('data.password_resets_required', 1);
        $this->getJson('/api/admin/audit/summary'.$query)->assertOk()
            ->assertJsonPath('data.by_action.authentication_login_failed', 4)
            ->assertJsonPath('data.by_action.authentication_login_succeeded', 1);
        $this->getJson('/api/admin/audit/'.$ids[0].$query)->assertOk()
            ->assertJsonPath('data.id', $ids[0])
            ->assertJsonMissingPath('data.user_agent')
            ->assertJsonMissingPath('data.old_values')
            ->assertJsonMissingPath('data.new_values');
        $this->getJson('/api/admin/audit/'.$ids[9].$query)->assertNotFound();
        $this->getJson('/api/admin/audit/'.$ids[10].$query)->assertNotFound();
        $this->getJson('/api/admin/dashboard/platform')->assertForbidden();
    }

    public function test_auth009_role_report_counts_only_live_users_in_the_callers_school(): void
    {
        SchoolBusinessTestDatabase::assertIsolated();
        $this->grant('school_role', ['view_admin_reports']);
        $this->withToken($this->batchBSchoolToken('admin'));
        $deleted = $this->user('admin')->replicate()->forceFill([
            'id' => (string) Str::uuid(), 'username' => 'deleted-'.Str::random(10), 'active' => false, 'is_deleted' => true,
        ]);
        $deleted->saveOrFail();
        $response = $this->postJson('/api/admin/reports/preview', ['report_type' => 'role_permission_summary'])->assertOk();
        $roles = collect($response->json('data.preview'))->keyBy('role_name');
        $this->assertSame(1, $roles['School Admin']['users']);
        $this->assertSame(0, $roles['Platform Super Administrator']['users']);
        $this->getJson('/api/admin/dashboard/school')->assertOk()->assertJsonPath('data.pending_user_actions', 0);
    }

    public function test_administrator_users_are_tenant_scoped_and_platform_roles_cannot_be_assigned(): void
    {
        $service = app(AdministratorUserService::class);
        $this->expectException(ModelNotFoundException::class);
        $service->find($this->user('admin'), $this->ids['other_admin']);
    }

    public function test_administrator_roles_prevent_platform_privilege_escalation(): void
    {
        $service = app(AdministratorRolePermissionService::class);
        $role = $service->create($this->user('admin'), 'Local Reviewer');
        $this->expectException(AuthorizationException::class);
        $service->assign($this->user('admin'), $role->id, ['access_platform_administration']);
    }

    public function test_school_lifecycle_requires_platform_permission_and_preserves_data(): void
    {
        $service = app(SchoolLifecycleAdministrationService::class);
        try {
            $service->transition($this->user('admin'), $this->ids['other_school'], 'suspended', 'Policy review');
            $this->fail('School administrator changed another school lifecycle.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
        $updated = $service->transition($this->user('platform'), $this->ids['other_school'], 'suspended', 'Policy review');
        $this->assertSame('suspended', $updated->lifecycle_state);
        $this->assertDatabaseHas('school_lifecycle_history', ['school_id' => $this->ids['other_school'], 'to_state' => 'suspended']);
        $this->assertDatabaseHas('schools', ['id' => $this->ids['other_school'], 'is_deleted' => false]);
    }

    public function test_admin_routes_have_explicit_permission_middleware_and_legacy_mutations_are_disabled(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes());
        foreach (['api/admin/dashboard', 'api/admin/users', 'api/admin/platform/schools', 'api/admin/imports/preview', 'api/admin/system-health'] as $uri) {
            $route = $routes->first(fn ($item) => $item->uri() === $uri);
            $this->assertNotNull($route, $uri);
            $this->assertNotNull(collect($route->gatherMiddleware())->first(fn ($middleware) => str_starts_with($middleware, 'permission:')), $uri);
        }
        $this->assertNull($routes->first(fn ($item) => $item->uri() === 'api/users' && in_array('POST', $item->methods(), true)));
        $this->assertNull($routes->first(fn ($item) => $item->uri() === 'api/schools/{id}' && in_array('DELETE', $item->methods(), true)));
    }

    public function test_administrator_security_resource_redacts_password_tokens_storage_and_payloads_recursively(): void
    {
        $data = (new AdministratorSafeResource(['id' => 'safe', 'password_hash' => 'secret', 'storage_id' => 'private', 'nested' => ['push_token' => 'secret', 'name' => 'visible']]))->toArray(Request::create('/'));
        $this->assertSame(['id' => 'safe', 'nested' => ['name' => 'visible']], $data);
    }

    public function test_invalid_lifecycle_transition_and_missing_reason_are_rejected(): void
    {
        $this->expectException(ValidationException::class);
        app(SchoolLifecycleAdministrationService::class)->transition($this->user('platform'), $this->ids['other_school'], 'locked', null);
    }

    public function test_administrator_import_routes_require_permission_and_never_expose_storage(): void
    {
        $route = collect(Route::getRoutes())->first(fn ($item) => $item->uri() === 'api/admin/imports/preview');
        $this->assertContains('permission:manage_data_imports', $route->gatherMiddleware());
        $source = file_get_contents(app_path('Services/Administrator/AdministratorImportService.php'));
        $this->assertStringContainsString('->only($this->safeColumns())', $source);
        $this->assertStringNotContainsString("'storage_id', 'source_hash'", $source);
    }

    public function test_administrator_system_health_is_read_only_secret_free_and_bounded(): void
    {
        $source = file_get_contents(app_path('Services/Administrator/AdministratorOperationsService.php'));
        $this->assertStringNotContainsString('env(', $source);
        $this->assertStringNotContainsString('Artisan::call', $source);
        $this->assertStringNotContainsString('DB_PASSWORD', $source);
        $this->assertStringContainsString("'migration_count'", $source);
    }

    public function test_role_permission_delegation_accepts_permission_held_only_by_secondary_role(): void
    {
        $secondaryRoleId = $this->createSchoolRole(
            'Delegation Secondary Authority'
        );

        $targetRoleId = $this->createSchoolRole(
            'Delegation Target Role'
        );

        $permissionName = 'delegation_secondary_only_permission';

        $this->grantPermissionToRoleId(
            $secondaryRoleId,
            $permissionName
        );

        DB::table('user_roles')->insert([
            'user_id' => $this->ids['admin'],
            'role_id' => $secondaryRoleId,
        ]);

        $this->assertFalse(
            $this->roleHasPermission(
                $this->ids['school_role'],
                $permissionName
            )
        );

        app(AdministratorRolePermissionService::class)->assign(
            $this->user('admin'),
            $targetRoleId,
            [$permissionName]
        );

        $this->assertTrue(
            $this->roleHasPermission(
                $targetRoleId,
                $permissionName
            )
        );
    }

    public function test_role_permission_delegation_rejects_permission_outside_effective_role_union(): void
    {
        $secondaryRoleId = $this->createSchoolRole(
            'Delegation Limited Authority'
        );

        $targetRoleId = $this->createSchoolRole(
            'Delegation Restricted Target'
        );

        $this->grantPermissionToRoleId(
            $secondaryRoleId,
            'delegation_allowed_permission'
        );

        DB::table('user_roles')->insert([
            'user_id' => $this->ids['admin'],
            'role_id' => $secondaryRoleId,
        ]);

        $outsidePermission = 'delegation_outside_effective_union';

        $this->ensurePermission($outsidePermission);

        try {
            app(AdministratorRolePermissionService::class)->assign(
                $this->user('admin'),
                $targetRoleId,
                [$outsidePermission]
            );

            $this->fail(
                'Administrator granted a permission outside the effective role union.'
            );
        } catch (AuthorizationException) {
            $this->assertFalse(
                $this->roleHasPermission(
                    $targetRoleId,
                    $outsidePermission
                )
            );
        }
    }

    public function test_user_role_assignment_accepts_target_role_covered_by_secondary_role_authority(): void
    {
        $secondaryRoleId = $this->createSchoolRole(
            'Assignment Secondary Authority'
        );

        $targetRoleId = $this->createSchoolRole(
            'Assignment Covered Target'
        );

        $permissionName = 'assignment_secondary_only_permission';

        $this->grantPermissionToRoleId(
            $secondaryRoleId,
            $permissionName
        );

        $this->grantPermissionToRoleId(
            $targetRoleId,
            $permissionName
        );

        DB::table('user_roles')->insert([
            'user_id' => $this->ids['admin'],
            'role_id' => $secondaryRoleId,
        ]);

        $this->assertFalse(
            $this->roleHasPermission(
                $this->ids['school_role'],
                $permissionName
            )
        );

        $updated = app(AdministratorUserService::class)->update(
            $this->user('admin'),
            $this->ids['teacher'],
            [
                'role_id' => $targetRoleId,
            ]
        );

        $this->assertSame(
            $targetRoleId,
            $updated->role_id
        );
    }

    public function test_user_role_assignment_rejects_target_role_outside_effective_role_union(): void
    {
        $secondaryRoleId = $this->createSchoolRole(
            'Assignment Limited Authority'
        );

        $targetRoleId = $this->createSchoolRole(
            'Assignment Excessive Target'
        );

        $this->grantPermissionToRoleId(
            $secondaryRoleId,
            'assignment_allowed_permission'
        );

        $outsidePermission = 'assignment_outside_effective_union';

        $this->grantPermissionToRoleId(
            $targetRoleId,
            $outsidePermission
        );

        DB::table('user_roles')->insert([
            'user_id' => $this->ids['admin'],
            'role_id' => $secondaryRoleId,
        ]);

        try {
            app(AdministratorUserService::class)->update(
                $this->user('admin'),
                $this->ids['teacher'],
                [
                    'role_id' => $targetRoleId,
                ]
            );

            $this->fail(
                'Administrator assigned a role containing permissions outside the effective role union.'
            );
        } catch (AuthorizationException) {
            $this->assertSame(
                $this->ids['teacher_role'],
                $this->user('teacher')->role_id
            );
        }
    }

    public function test_school_delegation_role_counts_exclude_other_schools(): void
    {
        $service = app(AdministratorRolePermissionService::class);
        $admin = $this->user('admin');

        $role = $service->roles($admin)
            ->firstWhere('id', $this->ids['school_role']);

        $this->assertNotNull($role);
        $this->assertSame(1, (int) $role->users_count);
        $this->assertSame(
            1,
            (int) $service->role($admin, $this->ids['school_role'])->users_count
        );
    }

    public function test_school_delegation_adds_exam_officer_without_replacing_teacher_role(): void
    {
        $roleId = $this->createSchoolRole('Exam Officer');
        $permission = 'generate_report_cards';

        $this->grantPermissionToRoleId($this->ids['school_role'], $permission);
        $this->grantPermissionToRoleId($roleId, $permission);

        $before = $this->user('teacher')->role_id;

        app(AdministratorUserService::class)->assignSecondaryRole(
            $this->user('admin'),
            $this->ids['teacher'],
            $roleId
        );

        $teacher = $this->user('teacher');

        $this->assertSame($before, $teacher->role_id);
        $this->assertDatabaseHas('user_roles', [
            'user_id' => $teacher->id,
            'role_id' => $roleId,
        ]);
        $this->assertTrue(
            app(AuthContextService::class)
                ->hasPermission($teacher, $permission)
        );
    }

    public function test_school_delegation_rejects_cross_school_users_and_roles_without_changes(): void
    {
        $localRole = $this->createSchoolRole('Local Exam Officer');
        $foreignRole = $this->createSchoolRole('Foreign Exam Officer');
        DB::table('roles')->where('id', $foreignRole)
            ->update(['school_id' => $this->ids['other_school']]);

        DB::table('user_roles')->insert([
            'user_id' => $this->ids['other_admin'],
            'role_id' => $foreignRole,
        ]);

        $service = app(AdministratorUserService::class);

        foreach ([
            [$this->ids['other_admin'], $localRole],
            [$this->ids['teacher'], $foreignRole],
            [$this->ids['other_admin'], $foreignRole],
        ] as [$userId, $roleId]) {
            foreach (['assignSecondaryRole', 'revokeSecondaryRole'] as $method) {
                $before = DB::table('user_roles')
                    ->orderBy('user_id')->orderBy('role_id')->get()->toJson();
                $userBefore = User::findOrFail($userId)->getRawOriginal();

                try {
                    $service->$method($this->user('admin'), $userId, $roleId);
                    $this->fail('Cross-school delegation was accepted.');
                } catch (ModelNotFoundException) {
                    $this->assertSame(
                        $before,
                        DB::table('user_roles')->orderBy('user_id')
                            ->orderBy('role_id')->get()->toJson()
                    );
                    $this->assertSame(
                        $userBefore,
                        User::findOrFail($userId)->getRawOriginal()
                    );
                }
            }
        }
    }

    public function test_school_delegation_rejects_permissions_the_administrator_does_not_hold(): void
    {
        $roleId = $this->createSchoolRole('Restricted Exam Officer');
        $permission = 'delegation_unheld_'.Str::random(12);
        $this->grantPermissionToRoleId($roleId, $permission);

        try {
            app(AdministratorUserService::class)->assignSecondaryRole(
                $this->user('admin'), $this->ids['teacher'], $roleId
            );
            $this->fail('An excessive role was assigned.');
        } catch (AuthorizationException) {
            $this->assertDatabaseMissing('user_roles', [
                'user_id' => $this->ids['teacher'],
                'role_id' => $roleId,
            ]);
            $this->assertSame(
                $this->ids['teacher_role'], $this->user('teacher')->role_id
            );
        }
    }

    public function test_school_delegation_revocation_is_idempotent_and_preserves_primary_role(): void
    {
        $roleId = $this->createSchoolRole('Revocable Exam Officer');
        $permission = 'delegation_revocable_'.Str::random(12);
        $this->grantPermissionToRoleId($this->ids['school_role'], $permission);
        $this->grantPermissionToRoleId($roleId, $permission);
        $service = app(AdministratorUserService::class);
        $generation = (int) $this->user('teacher')->auth_generation;

        $service->assignSecondaryRole(
            $this->user('admin'), $this->ids['teacher'], $roleId
        );
        $service->assignSecondaryRole(
            $this->user('admin'), $this->ids['teacher'], $roleId
        );

        $this->assertSame(1, DB::table('user_roles')
            ->where('user_id', $this->ids['teacher'])
            ->where('role_id', $roleId)->count());

        $service->revokeSecondaryRole(
            $this->user('admin'), $this->ids['teacher'], $roleId
        );
        $service->revokeSecondaryRole(
            $this->user('admin'), $this->ids['teacher'], $roleId
        );

        $teacher = $this->user('teacher');
        $this->assertSame($this->ids['teacher_role'], $teacher->role_id);
        $this->assertSame($generation + 1, (int) $teacher->auth_generation);
        $this->assertDatabaseMissing('user_roles', [
            'user_id' => $teacher->id,
            'role_id' => $roleId,
        ]);
        $this->assertFalse(
            app(AuthContextService::class)
                ->hasPermission($teacher, $permission)
        );
    }

    public function test_school_delegation_rolls_back_when_audit_recording_fails(): void
    {
        $roleId = $this->createSchoolRole('Audited Exam Officer');

        $this->mock(AdministratorAuditService::class)
            ->shouldReceive('record')->once()
            ->andThrow(new \RuntimeException('Simulated audit failure.'));

        try {
            app(AdministratorUserService::class)->assignSecondaryRole(
                $this->user('admin'), $this->ids['teacher'], $roleId
            );
            $this->fail('Assignment succeeded without its audit record.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated audit failure.', $exception->getMessage());
            $this->assertDatabaseMissing('user_roles', [
                'user_id' => $this->ids['teacher'],
                'role_id' => $roleId,
            ]);
        }
    }

    public function test_school_delegation_http_assignment_and_revocation_preserve_teacher_role(): void
    {
        $roleId = $this->createSchoolRole('HTTP Exam Officer');
        $permission = 'generate_report_cards';
        $this->grantPermissionToRoleId($this->ids['school_role'], $permission);
        $this->grantPermissionToRoleId($roleId, $permission);
        $url = '/api/admin/users/'.$this->ids['teacher'].'/roles/'.$roleId;
        $token = JWTAuth::fromUser($this->user('admin'));

        $this->withToken($token)->postJson($url)->assertOk();
        $this->assertDatabaseHas('user_roles', [
            'user_id' => $this->ids['teacher'], 'role_id' => $roleId,
        ]);
        $this->assertSame(
            $this->ids['teacher_role'], $this->user('teacher')->role_id
        );
        $this->assertTrue(
            app(AuthContextService::class)
                ->hasPermission($this->user('teacher'), $permission)
        );

        $this->withToken($token)->deleteJson($url)->assertOk();
        $this->assertDatabaseMissing('user_roles', [
            'user_id' => $this->ids['teacher'], 'role_id' => $roleId,
        ]);
        $this->assertSame(
            $this->ids['teacher_role'], $this->user('teacher')->role_id
        );
        $this->assertDatabaseHas('audit_logs', [
            'school_id' => $this->ids['school'],
            'user_id' => $this->ids['admin'],
            'record_id' => $this->ids['teacher'],
            'action' => 'administrator_secondary_role_revoked',
        ]);
    }

    public function test_school_delegation_http_rejects_foreign_school_targets(): void
    {
        $roleId = $this->createSchoolRole('HTTP Local Officer');
        $token = JWTAuth::fromUser($this->user('admin'));
        $url = '/api/admin/users/'.$this->ids['other_admin'].'/roles/'.$roleId;
        $before = $this->user('other_admin')->getRawOriginal();

        $this->withToken($token)->postJson($url)->assertNotFound();
        $this->withToken($token)->deleteJson($url)->assertNotFound();

        $this->assertSame($before, $this->user('other_admin')->getRawOriginal());
        $this->assertDatabaseMissing('user_roles', [
            'user_id' => $this->ids['other_admin'], 'role_id' => $roleId,
        ]);
    }

    public function test_school_delegation_http_requires_both_action_permissions(): void
    {
        $roleId = $this->createSchoolRole('HTTP Permission Guard');
        $permissionId = $this->ensurePermission('assign_school_permissions');
        DB::table('role_permissions')
            ->where('role_id', $this->ids['school_role'])
            ->where('permission_id', $permissionId)->delete();

        $token = JWTAuth::fromUser($this->user('admin'));
        $url = '/api/admin/users/'.$this->ids['teacher'].'/roles/'.$roleId;

        $this->withToken($token)->postJson($url)->assertForbidden();
        $this->withToken($token)->deleteJson($url)->assertForbidden();
        $this->assertDatabaseMissing('user_roles', [
            'user_id' => $this->ids['teacher'], 'role_id' => $roleId,
        ]);
    }

    public function test_authorized_administrator_unlocks_school_user(): void
    {
        $this->grant('school_role', ['unlock_school_users']);

        $teacher = $this->user('teacher');
        $teacher->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save();

        $token = JWTAuth::fromUser($this->user('admin'));

        $this->withToken($token)
            ->postJson('/api/admin/users/'.$teacher->id.'/unlock')
            ->assertOk();

        $teacher->refresh();

        $this->assertSame(0, (int) $teacher->failed_login_attempts);
        $this->assertNull($teacher->account_locked_until);

        $this->assertTrue(
            DB::table('audit_logs')
                ->where('school_id', $this->ids['school'])
                ->where('user_id', $this->ids['admin'])
                ->where('record_id', $teacher->id)
                ->where('table_name', 'users')
                ->where('module', 'Administrator Portal')
                ->where('action', 'administrator_user_unlock')
                ->exists()
        );
    }

    public function test_ul10_disabled_account_remains_disabled_after_unlock(): void
    {
        $this->assertUl10LifecyclePreserved(false, false);
    }

    public function test_ul10_suspended_inactive_account_remains_suspended_after_unlock(): void
    {
        $this->assertUl10LifecyclePreserved(false, true);
    }

    public function test_ul10_suspension_alone_remains_authoritative_after_unlock(): void
    {
        $this->assertUl10LifecyclePreserved(true, true);
    }

    private function assertUl10LifecyclePreserved(bool $active, bool $suspended): void
    {
        $this->grant('school_role', ['unlock_school_users']);
        $teacher = $this->user('teacher');
        $credentials = [
            'username' => $teacher->username,
            'password' => 'password',
            'school_code' => DB::table('schools')->where('id', $teacher->school_id)->value('school_code'),
        ];

        $login = $this->postJson('/api/auth/login', $credentials)->assertOk();
        $token = $login->json('data.token');
        $this->assertIsString($token);
        $this->assertNotEmpty($token);
        $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $this->assertTrue($teacher->refresh()->forceFill([
            'active' => $active,
            'suspended_at' => $suspended ? now()->subMinute() : null,
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save());
        $teacher->refresh();
        $this->assertSame($active, $teacher->active);
        $this->assertSame($suspended, $teacher->suspended_at !== null);
        $this->assertSame(5, (int) $teacher->failed_login_attempts);
        $this->assertTrue($teacher->account_locked_until->isFuture());
        $before = $teacher->getRawOriginal();
        $audit = DB::table('audit_logs')->where('record_id', $teacher->id)
            ->where('action', 'administrator_user_unlock');
        $this->assertSame(0, (clone $audit)->count());

        $adminToken = JWTAuth::fromUser($this->user('admin'));
        $this->withToken($adminToken)
            ->postJson('/api/admin/users/'.$teacher->id.'/unlock')
            ->assertOk();

        $teacher->refresh();
        $this->assertSame(0, (int) $teacher->failed_login_attempts);
        $this->assertNull($teacher->account_locked_until);
        $this->assertSame($active, $teacher->active);
        $this->assertSame($before['suspended_at'], $teacher->getRawOriginal('suspended_at'));
        $this->assertSame($before['auth_generation'], $teacher->getRawOriginal('auth_generation'));
        $this->assertFalse(app(AccountLockoutService::class)->canAttempt($teacher));
        $this->assertSame(1, (clone $audit)->count());
        $this->assertSame(1, (clone $audit)->where('school_id', $teacher->school_id)
            ->where('user_id', $this->ids['admin'])->where('table_name', 'users')->count());

        $this->flushHeaders();
        $this->postJson('/api/auth/login', $credentials)
            ->assertUnauthorized()->assertExactJson(['success' => false, 'message' => 'Unauthenticated.']);
        $me = $this->withToken($token)->getJson('/api/auth/me');
        $this->assertContains($me->status(), [401, 403]);
        $refresh = $this->withToken($token)->postJson('/api/auth/refresh');
        $this->assertContains($refresh->status(), [401, 403]);
        $refresh->assertJsonMissingPath('token')->assertJsonMissingPath('data.token');
        $teacher->refresh();
        $this->assertSame($active, $teacher->active);
        $this->assertSame($before['suspended_at'], $teacher->getRawOriginal('suspended_at'));
        $this->assertSame(0, (int) $teacher->failed_login_attempts);
        $this->assertNull($teacher->account_locked_until);
        $this->assertSame(1, (clone $audit)->count());
    }

    public function test_ul11_active_account_preserves_complete_security_state(): void
    {
        $this->assertUl11Snapshot(false, false, false);
    }

    public function test_ul11_restricted_account_preserves_complete_security_state(): void
    {
        $this->assertUl11Snapshot(true, true, false);
    }

    public function test_ul11_deleted_account_rejection_preserves_complete_security_state(): void
    {
        $this->assertUl11Snapshot(true, true, true);
    }

    private function assertUl11Snapshot(bool $restricted, bool $firstLogin, bool $deleted): void
    {
        $this->grant('school_role', ['unlock_school_users']);
        $teacher = $this->user('teacher');
        $secondary = $this->createSchoolRole('UL11 Secondary '.Str::random(12));
        $this->assertTrue(DB::table('user_roles')->insert(['user_id' => $teacher->id, 'role_id' => $secondary]));
        $this->assertTrue($teacher->forceFill([
            'first_name' => 'UL11', 'middle_name' => 'Snapshot', 'last_name' => 'Preserved',
            'email' => 'ul11-'.Str::uuid().'@example.test',
            'auth_generation' => 7, 'invitation_generation' => 3,
            'active' => ! $restricted, 'suspended_at' => $restricted ? now()->subHour() : null,
            'first_login' => $firstLogin, 'temporary_password' => $firstLogin,
            'temporary_password_expires_at' => $firstLogin ? now()->addHour() : null,
            'force_password_reset_at' => $restricted ? now()->subMinute() : null,
            'password_changed_at' => now()->subDay(), 'last_failed_login' => now()->subMinute(),
            'failed_login_attempts' => 5, 'account_locked_until' => now()->addMinutes(15),
        ])->save());
        $teacher->refresh();
        $binding = app(AuthenticationCredentialBindingService::class);
        $bound = $binding->attributesFor($teacher);
        foreach ([false, true] as $revoked) {
            $this->assertTrue(DB::table('authentication_sessions')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $teacher->id,
                'school_id' => $teacher->school_id, 'token_jti_hash' => hash('sha256', (string) Str::uuid()),
                'authenticated_at' => now()->subHour(), 'revoked_at' => $revoked ? now()->subMinute() : null,
                'created_at' => now()->subHour(), 'updated_at' => now()->subMinute(),
            ]));
            $challenge = AuthenticationChallenge::create(array_merge([
                'id' => (string) Str::uuid(), 'user_id' => $teacher->id,
                'school_id' => $teacher->school_id, 'otp_hash' => bcrypt('482731'),
                'purpose' => 'first_login', 'failed_attempts' => 1, 'resend_count' => 0,
                'last_sent_at' => now(), 'expires_at' => now()->addMinutes(10),
                'consumed_at' => $revoked ? now()->subMinute() : null,
                'challenge_nonce_hash' => hash('sha256', (string) Str::uuid()),
                'ip_hash' => null, 'user_agent_hash' => null,
            ], $bound));
            $this->assertTrue($challenge->exists);
            $this->assertTrue($binding->matches($challenge->fresh(), $teacher));
        }
        if ($deleted) {
            $this->assertSame(1, DB::table('users')->where('id', $teacher->id)->update(['is_deleted' => true, 'deleted_at' => now()]));
        }
        $snapshot = static function () use ($teacher): array {
            $result = [];
            foreach (['users', 'user_roles', 'authentication_sessions', 'authentication_challenges', 'schools', 'roles', 'role_permissions'] as $table) {
                $query = DB::table($table)->useWritePdo();
                if ($table === 'users') {
                    $query->where('id', $teacher->id);
                } elseif ($table === 'schools') {
                    $query->where('id', $teacher->school_id);
                } elseif (! in_array($table, ['roles', 'role_permissions'], true)) {
                    $query->where('user_id', $teacher->id);
                }
                $rows = $query->get()->map(static fn ($row) => (array) $row)->all();
                usort($rows, static fn ($a, $b) => strcmp(serialize($a), serialize($b)));
                $result[$table] = $rows;
            }

            return $result;
        };
        $before = $snapshot();
        $this->assertCount(1, $before['users']);
        $this->assertNotEmpty($before['user_roles']);
        $this->assertCount(2, $before['authentication_sessions']);
        $this->assertCount(2, $before['authentication_challenges']);
        $this->assertCount(1, $before['schools']);
        $this->assertSame(5, (int) $before['users'][0]['failed_login_attempts']);
        $this->assertNotNull($before['users'][0]['account_locked_until']);
        $audit = DB::table('audit_logs')->where('record_id', $teacher->id)->where('action', 'administrator_user_unlock');
        $this->assertSame(0, (clone $audit)->count());
        $response = $this->withToken(JWTAuth::fromUser($this->user('admin')))->postJson('/api/admin/users/'.$teacher->id.'/unlock');
        $after = $snapshot();
        if ($deleted) {
            $response->assertNotFound();
            $this->assertSame(hash('sha256', serialize($before)), hash('sha256', serialize($after)));
            $this->assertSame(0, (clone $audit)->count());

            return;
        }
        $response->assertOk();
        $this->assertCount(1, $after['users']);
        $this->assertSame(0, (int) $after['users'][0]['failed_login_attempts']);
        $this->assertNull($after['users'][0]['account_locked_until']);
        $this->assertNotNull($after['users'][0]['updated_at']);
        $this->assertTrue(strtotime($after['users'][0]['updated_at']) >= strtotime($before['users'][0]['updated_at']));
        foreach (['failed_login_attempts', 'account_locked_until', 'updated_at'] as $allowed) {
            unset($before['users'][0][$allowed], $after['users'][0][$allowed]);
        }
        foreach ($before as $table => $rows) {
            $this->assertSame(hash('sha256', serialize($rows)), hash('sha256', serialize($after[$table])), 'UL11 unexpected persisted change in '.$table);
        }
        $this->assertSame(hash('sha256', serialize($bound)), hash('sha256', serialize($binding->attributesFor($teacher->fresh()))));
        $this->assertSame(1, (clone $audit)->count());
        $this->assertSame(1, (clone $audit)->where('school_id', $teacher->school_id)->where('user_id', $this->ids['admin'])->count());
    }

    public function test_ul12_successful_unlock_has_exact_audit_payload(): void
    {
        $this->grant('school_role', ['unlock_school_users']);
        $teacher = $this->user('teacher');
        $actor = $this->user('admin');
        $this->assertTrue($teacher->forceFill(['failed_login_attempts' => 5, 'account_locked_until' => now()->addMinutes(15)])->save());
        $teacher->refresh();
        $before = ['failed_login_attempts' => 5, 'account_locked_until' => $teacher->account_locked_until->toISOString()];
        $audit = DB::table('audit_logs')->where('action', 'administrator_user_unlock');
        $count = (clone $audit)->count();
        $start = now()->startOfSecond();
        $token = JWTAuth::fromUser($actor);
        $this->withToken($token)->postJson('/api/admin/users/'.$teacher->id.'/unlock')->assertOk();
        $end = now()->addSecond();
        $this->assertSame($count + 1, (clone $audit)->count());
        $rows = (clone $audit)->where('record_id', $teacher->id)->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertTrue(Str::isUuid($row->id));
        $this->assertSame($actor->id, $row->user_id);
        $this->assertSame($teacher->id, $row->record_id);
        $this->assertSame($teacher->school_id, $row->school_id);
        $this->assertSame('Administrator Portal', $row->module);
        $this->assertSame('administrator_user_unlock', $row->action);
        $this->assertSame('users', $row->table_name);
        $old = json_decode($row->old_values, true, 512, JSON_THROW_ON_ERROR);
        $new = json_decode($row->new_values, true, 512, JSON_THROW_ON_ERROR);
        ksort($old);
        ksort($before);
        ksort($new);
        $this->assertSame($before, $old);
        $this->assertSame(['account_locked_until' => null, 'action' => 'unlock', 'failed_login_attempts' => 0], $new);
        $this->assertNotNull($row->created_at);
        $timestamp = Carbon::parse($row->created_at);
        $this->assertTrue($timestamp->betweenIncluded($start, $end));
        $this->assertSame(0, (int) $teacher->fresh()->failed_login_attempts);
        $this->assertNull($teacher->fresh()->account_locked_until);
        $this->assertStringNotContainsString($teacher->password_hash, json_encode($row, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($token, json_encode($row, JSON_THROW_ON_ERROR));
        $this->assertNull($row->ip_address);
        $this->assertNull($row->user_agent);
    }

    public function test_ul12_corrupted_audit_identity_rolls_back(): void
    {
        $this->assertUl12Corruption("NEW.module := 'UL12 corrupted';");
    }

    public function test_ul12_corrupted_audit_before_state_rolls_back(): void
    {
        $this->assertUl12Corruption("NEW.old_values := '{\"failed_login_attempts\":99}';");
    }

    public function test_ul12_corrupted_audit_after_state_rolls_back(): void
    {
        $this->assertUl12Corruption("NEW.new_values := '{\"failed_login_attempts\":99}';");
    }

    public function test_ul12_corrupted_audit_timestamp_rolls_back(): void
    {
        $this->assertUl12Corruption("NEW.created_at := NEW.created_at - interval '1 day';");
    }

    private function assertUl12Corruption(string $mutation): void
    {
        $db = DB::connection();
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('pgsql', $db->getDriverName());
        $this->assertSame('shuleos_assessment_fk_test', $db->getDatabaseName());
        $this->assertSame('shuleos_assessment_fk_test', $db->selectOne('select current_database() as name')->name);
        $this->grant('school_role', ['unlock_school_users']);
        $teacher = $this->user('teacher');
        $this->assertTrue($teacher->forceFill(['failed_login_attempts' => 5, 'account_locked_until' => now()->addMinutes(15)])->save());
        $before = $teacher->fresh()->getRawOriginal();
        $audit = $db->table('audit_logs')->orderBy('id');
        $digest = static fn () => hash('sha256', serialize((clone $audit)->get()->all()));
        $baseline = $digest();
        $token = JWTAuth::fromUser($this->user('admin'));
        $suffix = bin2hex(random_bytes(8));
        $function = 'ul12_fn_'.$suffix;
        $trigger = 'ul12_tr_'.$suffix;
        $target = $db->getPdo()->quote((string) $teacher->id);
        $this->assertNotFalse($target);
        try {
            $db->unprepared("CREATE FUNCTION pg_temp.{$function}() RETURNS trigger LANGUAGE plpgsql AS \$ul12\$ BEGIN IF NEW.action = 'administrator_user_unlock' AND NEW.record_id::text = {$target} THEN {$mutation} END IF; RETURN NEW; END; \$ul12\$");
            $db->unprepared("CREATE TRIGGER {$trigger} BEFORE INSERT ON public.audit_logs FOR EACH ROW EXECUTE FUNCTION pg_temp.{$function}()");
            $this->assertSame(1, (int) $db->selectOne('select count(*) as n from pg_trigger where tgname = ? and not tgisinternal', [$trigger])->n);
            $this->withoutExceptionHandling();
            $caught = null;
            try {
                $this->withToken($token)->postJson('/api/admin/users/'.$teacher->id.'/unlock');
            } catch (\RuntimeException $exception) {
                $caught = $exception;
            } finally {
                $this->withExceptionHandling();
            }
            $this->assertNotNull($caught, 'UL12 unlock accepted corrupted audit attributes.');
            $this->assertSame('Unlock audit persistence verification failed.', $caught->getMessage());
            $this->assertSame($before, $teacher->fresh()->getRawOriginal());
            $this->assertSame($baseline, $digest());
        } finally {
            $db->unprepared("DROP TRIGGER IF EXISTS {$trigger} ON public.audit_logs");
            $db->unprepared("DROP FUNCTION IF EXISTS pg_temp.{$function}()");
        }
        $this->assertSame(0, (int) $db->selectOne('select count(*) as n from pg_trigger where tgname = ?', [$trigger])->n);
    }

    public function test_teacher_without_unlock_permission_cannot_unlock_school_user(): void
    {
        $permissionId = $this->ensurePermission('unlock_school_users');

        DB::table('role_permissions')
            ->where('role_id', $this->ids['teacher_role'])
            ->where('permission_id', $permissionId)
            ->delete();

        $this->assertDatabaseMissing('role_permissions', [
            'role_id' => $this->ids['teacher_role'],
            'permission_id' => $permissionId,
        ]);

        $target = $this->user('admin');

        $this->assertTrue($target->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save());

        $target->refresh();

        $this->assertSame(5, (int) $target->failed_login_attempts);
        $this->assertNotNull($target->account_locked_until);
        $this->assertTrue($target->account_locked_until->isFuture());

        $before = $target->getRawOriginal();

        $auditCount = DB::table('audit_logs')
            ->where('action', 'administrator_user_unlock')
            ->count();

        $token = JWTAuth::fromUser($this->user('teacher'));

        $this->withToken($token)
            ->postJson('/api/admin/users/'.$target->id.'/unlock')
            ->assertForbidden();

        $this->assertSame(
            $before,
            $target->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $auditCount,
            DB::table('audit_logs')
                ->where('action', 'administrator_user_unlock')
                ->count()
        );
    }

    public function test_ul04_administrator_without_unlock_permission_cannot_unlock_school_user(): void
    {
        $permissionId = $this->ensurePermission('unlock_school_users');

        DB::table('role_permissions')
            ->where('role_id', $this->ids['school_role'])
            ->where('permission_id', $permissionId)
            ->delete();

        $this->assertDatabaseMissing('role_permissions', [
            'role_id' => $this->ids['school_role'],
            'permission_id' => $permissionId,
        ]);

        $actor = $this->user('admin');
        $access = app(AdministratorPortalAccessService::class);

        $this->assertFalse($access->scope($actor)['platform']);
        $this->assertFalse($access->has($actor, 'unlock_school_users'));

        $target = $this->user('teacher');

        $this->assertTrue($target->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save());

        $target->refresh();

        $this->assertSame(5, (int) $target->failed_login_attempts);
        $this->assertNotNull($target->account_locked_until);
        $this->assertTrue($target->account_locked_until->isFuture());

        $before = $target->getRawOriginal();

        $auditCount = DB::table('audit_logs')
            ->where('action', 'administrator_user_unlock')
            ->count();

        $token = JWTAuth::fromUser($actor);

        $this->withToken($token)
            ->postJson('/api/admin/users/'.$target->id.'/unlock')
            ->assertForbidden();

        $this->assertSame(
            $before,
            $target->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $auditCount,
            DB::table('audit_logs')
                ->where('action', 'administrator_user_unlock')
                ->count()
        );
    }

    public function test_administrator_cannot_unlock_user_from_another_school(): void
    {
        $this->grant('school_role', ['unlock_school_users']);

        $actor = $this->user('admin');
        $target = $this->user('other_admin');
        $access = app(AdministratorPortalAccessService::class);

        $this->assertFalse($access->scope($actor)['platform']);
        $this->assertTrue($access->has($actor, 'unlock_school_users'));

        $this->assertSame($this->ids['school'], $actor->school_id);
        $this->assertSame($this->ids['other_school'], $target->school_id);
        $this->assertNotSame($actor->school_id, $target->school_id);

        $this->assertTrue($target->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save());

        $target->refresh();

        $this->assertSame(5, (int) $target->failed_login_attempts);
        $this->assertNotNull($target->account_locked_until);
        $this->assertTrue($target->account_locked_until->isFuture());

        $before = $target->getRawOriginal();

        $auditCount = DB::table('audit_logs')
            ->where('action', 'administrator_user_unlock')
            ->count();

        $token = JWTAuth::fromUser($actor);

        $this->withToken($token)
            ->postJson('/api/admin/users/'.$target->id.'/unlock')
            ->assertNotFound();

        $this->assertSame(
            $before,
            $target->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $auditCount,
            DB::table('audit_logs')
                ->where('action', 'administrator_user_unlock')
                ->count()
        );
    }

    public function test_administrator_unlock_rolls_back_when_audit_recording_fails(): void
    {
        $this->grant('school_role', ['unlock_school_users']);

        $teacher = $this->user('teacher');
        $teacher->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save();

        $before = $teacher->fresh()->getRawOriginal();

        $this->mock(AdministratorAuditService::class)
            ->shouldReceive('record')
            ->once()
            ->andThrow(new \RuntimeException('Simulated unlock audit failure.'));

        $token = JWTAuth::fromUser($this->user('admin'));

        $this->withoutExceptionHandling();

        try {
            $this->withToken($token)
                ->postJson('/api/admin/users/'.$teacher->id.'/unlock');

            $this->fail('Unlock succeeded without its audit record.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Simulated unlock audit failure.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            $before,
            $teacher->fresh()->getRawOriginal()
        );
    }

    public function test_ul02_cancelled_unlock_save_cannot_return_success(): void
    {
        $this->grant('school_role', ['unlock_school_users']);

        $teacher = $this->user('teacher');

        $this->assertTrue($teacher->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save());

        $before = $teacher->fresh()->getRawOriginal();

        $token = JWTAuth::fromUser($this->user('admin'));

        $dispatcher = User::getEventDispatcher();
        $this->assertNotNull($dispatcher);

        $saveAttempts = 0;

        User::setEventDispatcher(clone $dispatcher);

        try {
            User::saving(function (User $user) use ($teacher, &$saveAttempts) {
                if ($user->id === $teacher->id) {
                    $saveAttempts++;

                    return false;
                }

                return null;
            });

            $this->withToken($token)
                ->postJson('/api/admin/users/'.$teacher->id.'/unlock')
                ->assertStatus(500);
        } finally {
            User::setEventDispatcher($dispatcher);
        }

        $this->assertSame(1, $saveAttempts);
        $this->assertSame($before, $teacher->fresh()->getRawOriginal());
    }

    public function test_ul03_cancelled_unlock_save_cannot_create_success_audit(): void
    {
        $this->grant('school_role', ['unlock_school_users']);

        $teacher = $this->user('teacher');

        $this->assertTrue($teacher->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save());

        $before = $teacher->fresh()->getRawOriginal();

        $audit = DB::table('audit_logs')
            ->where('action', 'administrator_user_unlock')
            ->where('record_id', $teacher->id);

        $auditCount = $audit->count();

        $token = JWTAuth::fromUser($this->user('admin'));

        $dispatcher = User::getEventDispatcher();
        $this->assertNotNull($dispatcher);

        $saveAttempts = 0;

        User::setEventDispatcher(clone $dispatcher);

        try {
            User::saving(function (User $user) use ($teacher, &$saveAttempts) {
                if ($user->id === $teacher->id) {
                    $saveAttempts++;

                    return false;
                }

                return null;
            });

            $this->withoutExceptionHandling();

            try {
                $this->withToken($token)
                    ->postJson('/api/admin/users/'.$teacher->id.'/unlock');

                $this->fail('Cancelled unlock save was accepted.');
            } catch (\RuntimeException $exception) {
                $this->assertSame(
                    'Account unlock persistence failed.',
                    $exception->getMessage()
                );
            }
        } finally {
            User::setEventDispatcher($dispatcher);
            $this->withExceptionHandling();
        }

        $this->assertSame(1, $saveAttempts);
        $this->assertSame($before, $teacher->fresh()->getRawOriginal());
        $this->assertSame($auditCount, $audit->count());
    }

    public function test_ul02_ul03_silently_suppressed_unlock_write_is_rejected(): void
    {
        $connection = DB::connection();

        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('pgsql', $connection->getDriverName());
        $this->assertSame('shuleos_assessment_fk_test', $connection->getDatabaseName());
        $this->assertSame(
            'shuleos_assessment_fk_test',
            $connection->selectOne('select current_database() as name')->name
        );

        $this->grant('school_role', ['unlock_school_users']);

        $teacher = $this->user('teacher');

        $this->assertTrue($teacher->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save());

        $before = $teacher->fresh()->getRawOriginal();

        $this->assertSame(5, (int) $before['failed_login_attempts']);
        $this->assertNotNull($before['account_locked_until']);

        $audit = DB::table('audit_logs')
            ->where('action', 'administrator_user_unlock')
            ->where('record_id', $teacher->id);

        $auditCount = $audit->count();

        $token = JWTAuth::fromUser($this->user('admin'));

        $suffix = bin2hex(random_bytes(8));
        $function = 'ul_suppress_fn_'.$suffix;
        $trigger = 'ul_suppress_tr_'.$suffix;

        $target = $connection->getPdo()->quote((string) $teacher->id);

        $this->assertNotFalse($target);

        $functionCreated = false;
        $triggerCreated = false;

        try {
            $connection->unprepared("
                CREATE FUNCTION pg_temp.{$function}()
                RETURNS trigger
                LANGUAGE plpgsql
                AS \$body\$
                BEGIN
                    IF OLD.id::text = {$target}
                        AND NEW.failed_login_attempts = 0
                        AND NEW.account_locked_until IS NULL
                    THEN
                        RETURN NULL;
                    END IF;

                    RETURN NEW;
                END;
                \$body\$
            ");

            $functionCreated = true;

            $connection->unprepared("
                CREATE TRIGGER {$trigger}
                BEFORE UPDATE ON public.users
                FOR EACH ROW
                EXECUTE FUNCTION pg_temp.{$function}()
            ");

            $triggerCreated = true;

            $affected = $connection->table('users')
                ->where('id', $teacher->id)
                ->update([
                    'failed_login_attempts' => 0,
                    'account_locked_until' => null,
                ]);

            $this->assertSame(0, $affected);
            $this->assertSame($before, $teacher->fresh()->getRawOriginal());

            $this->withoutExceptionHandling();

            try {
                $this->withToken($token)
                    ->postJson('/api/admin/users/'.$teacher->id.'/unlock');

                $this->fail('Silently suppressed unlock write was accepted.');
            } catch (\RuntimeException $exception) {
                $this->assertSame(
                    'Account unlock state verification failed.',
                    $exception->getMessage()
                );
            }

            $this->assertSame($before, $teacher->fresh()->getRawOriginal());
            $this->assertSame($auditCount, $audit->count());
        } finally {
            $this->withExceptionHandling();

            if ($triggerCreated) {
                $connection->unprepared(
                    "DROP TRIGGER {$trigger} ON public.users"
                );
            }

            if ($functionCreated) {
                $connection->unprepared(
                    "DROP FUNCTION pg_temp.{$function}()"
                );
            }
        }

        $this->assertFalse(
            $connection->table('pg_catalog.pg_trigger')
                ->where('tgname', $trigger)
                ->exists()
        );
    }

    public function test_ul06_unlock_rolls_back_when_postgresql_rejects_audit_insert(): void
    {
        $this->assertUl06AuditFailureRollsBackUnlock(false);
    }

    public function test_ul06_unlock_rolls_back_when_postgresql_suppresses_audit_insert(): void
    {
        $this->assertUl06AuditFailureRollsBackUnlock(true);
    }

    private function assertUl06AuditFailureRollsBackUnlock(bool $suppress): void
    {
        $connection = DB::connection();

        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('pgsql', $connection->getDriverName());
        $this->assertSame('shuleos_assessment_fk_test', $connection->getDatabaseName());
        $this->assertSame(
            'shuleos_assessment_fk_test',
            $connection->selectOne('select current_database() as name')->name
        );

        $this->grant('school_role', ['unlock_school_users']);

        $teacher = $this->user('teacher');

        $this->assertTrue($teacher->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save());

        $teacher->refresh();

        $this->assertSame(5, (int) $teacher->failed_login_attempts);
        $this->assertNotNull($teacher->account_locked_until);
        $this->assertTrue($teacher->account_locked_until->isFuture());

        $before = $teacher->getRawOriginal();

        $auditCount = $connection->table('audit_logs')
            ->where('action', 'administrator_user_unlock')
            ->count();

        $token = JWTAuth::fromUser($this->user('admin'));

        $suffix = bin2hex(random_bytes(8));
        $function = 'ul_suppress_fn_'.$suffix;
        $trigger = 'ul_suppress_tr_'.$suffix;

        $targetId = $connection->getPdo()->quote((string) $teacher->id);

        $this->assertNotFalse($targetId);

        $failure = $suppress
            ? 'RETURN NULL;'
            : "RAISE EXCEPTION 'UL06 audit insertion rejected' USING ERRCODE = 'P0001';";

        $sql = <<<SQL
            CREATE FUNCTION pg_temp.{$function}()
            RETURNS trigger
            LANGUAGE plpgsql
            AS \$ul06\$
            BEGIN
                IF NEW.action = 'administrator_user_unlock'
                    AND NEW.record_id::text = {$targetId}
                THEN
                    {$failure}
                END IF;

                RETURN NEW;
            END;
            \$ul06\$
            SQL;

        try {
            $connection->unprepared($sql);

            $connection->unprepared(
                "CREATE TRIGGER {$trigger}
                BEFORE INSERT ON public.audit_logs
                FOR EACH ROW
                EXECUTE FUNCTION pg_temp.{$function}()"
            );

            $this->assertSame(
                1,
                (int) $connection->selectOne(
                    'select count(*) as total from pg_trigger where tgname = ? and not tgisinternal',
                    [$trigger]
                )->total
            );

            $this->withoutExceptionHandling();

            try {
                $this->withToken($token)
                    ->postJson('/api/admin/users/'.$teacher->id.'/unlock');

                $this->fail('Unlock succeeded despite PostgreSQL audit failure.');
            } catch (QueryException $exception) {
                $this->assertFalse($suppress);
                $this->assertSame('P0001', (string) $exception->getCode());
                $this->assertStringContainsString(
                    'UL06 audit insertion rejected',
                    $exception->getMessage()
                );
            } catch (\RuntimeException $exception) {
                $this->assertTrue($suppress);
                $this->assertSame(
                    'Unlock audit persistence verification failed.',
                    $exception->getMessage()
                );
            } finally {
                $this->withExceptionHandling();
            }

            $this->assertSame(
                $before,
                $teacher->fresh()->getRawOriginal()
            );

            $this->assertSame(
                $auditCount,
                $connection->table('audit_logs')
                    ->where('action', 'administrator_user_unlock')
                    ->count()
            );
        } finally {
            $connection->unprepared(
                "DROP TRIGGER IF EXISTS {$trigger} ON public.audit_logs"
            );

            $connection->unprepared(
                "DROP FUNCTION IF EXISTS pg_temp.{$function}()"
            );
        }

        $this->assertSame(
            0,
            (int) $connection->selectOne(
                'select count(*) as total from pg_trigger where tgname = ?',
                [$trigger]
            )->total
        );

        $this->assertSame(
            0,
            (int) $connection->selectOne(
                'select count(*) as total from pg_proc where proname = ?',
                [$function]
            )->total
        );
    }

    public function test_ul06_unlock_audit_rejects_missing_transaction(): void
    {
        $primary = DB::connection();
        $primaryName = DB::getDefaultConnection();
        $alias = 'ul06_boundary_'.Str::lower(Str::random(16));

        $this->assertSame('testing', app()->environment());
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('pgsql', $primary->getDriverName());
        $this->assertSame('shuleos_assessment_fk_test', $primary->getDatabaseName());
        $this->assertSame('shuleos_assessment_fk_test', $primary->selectOne('select current_database() as name')->name);

        $level = $primary->transactionLevel();

        $this->assertGreaterThan(0, $level);
        $this->assertTrue($primary->getPdo()->inTransaction());

        $actor = $this->user('admin');
        $target = $this->user('teacher');

        $this->assertTrue($target->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save());

        $before = $target->fresh()->getRawOriginal();

        $auditCount = $primary->table('audit_logs')
            ->where('action', 'administrator_user_unlock')
            ->count();

        $settings = $primary->getConfig();

        $this->assertEmpty($settings['url'] ?? null);
        $this->assertEmpty($settings['read'] ?? null);
        $this->assertEmpty($settings['write'] ?? null);

        config(['database.connections.'.$alias => $settings]);

        try {
            $secondary = DB::connection($alias);

            $this->assertNotSame($primary, $secondary);
            $this->assertSame('pgsql', $secondary->getDriverName());
            $this->assertSame('shuleos_assessment_fk_test', $secondary->getDatabaseName());
            $this->assertSame('shuleos_assessment_fk_test', $secondary->selectOne('select current_database() as name')->name);
            $this->assertNotSame($primary->getPdo(), $secondary->getPdo());
            $this->assertSame(0, $secondary->transactionLevel());
            $this->assertFalse($secondary->getPdo()->inTransaction());

            $actor->setConnection($alias);
            DB::setDefaultConnection($alias);

            $this->assertSame($secondary, DB::connection());
            $this->assertSame($secondary, $actor->getConnection());

            $secondaryAuditCount = $secondary->table('audit_logs')
                ->where('action', 'administrator_user_unlock')
                ->count();

            try {
                app(AdministratorAuditService::class)->record(
                    $actor,
                    'administrator_user_unlock',
                    'users',
                    $target->id,
                    ['failed_login_attempts' => 5],
                    ['failed_login_attempts' => 0],
                    (string) $target->school_id
                );

                $this->fail('Unlock audit accepted without an active transaction.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Unlock audit transaction mismatch.', $exception->getMessage());
            }

            $this->assertSame(0, $secondary->transactionLevel());
            $this->assertFalse($secondary->getPdo()->inTransaction());

            $this->assertSame(
                $secondaryAuditCount,
                $secondary->table('audit_logs')
                    ->where('action', 'administrator_user_unlock')
                    ->count()
            );
        } finally {
            DB::setDefaultConnection($primaryName);
            $actor->setConnection($primaryName);
            DB::purge($alias);
            config(['database.connections.'.$alias => null]);
        }

        $this->assertSame($primary, DB::connection());
        $this->assertSame($level, $primary->transactionLevel());
        $this->assertTrue($primary->getPdo()->inTransaction());
        $this->assertSame($before, $target->fresh()->getRawOriginal());

        $this->assertSame(
            $auditCount,
            $primary->table('audit_logs')
                ->where('action', 'administrator_user_unlock')
                ->count()
        );
    }

    public function test_ul06_unlock_rejects_mismatched_model_connection(): void
    {
        $primary = DB::connection();
        $primaryName = DB::getDefaultConnection();
        $suffix = Str::lower(Str::random(12));
        $alias = 'ul06_mismatch_'.$suffix;

        $this->assertSame('testing', app()->environment());
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('pgsql', $primary->getDriverName());
        $this->assertSame('shuleos_assessment_fk_test', $primary->getDatabaseName());
        $this->assertSame('shuleos_assessment_fk_test', $primary->selectOne('select current_database() as name')->name);

        $level = $primary->transactionLevel();

        $this->assertGreaterThan(0, $level);
        $this->assertTrue($primary->getPdo()->inTransaction());

        $settings = $primary->getConfig();

        $this->assertEmpty($settings['url'] ?? null);
        $this->assertEmpty($settings['read'] ?? null);
        $this->assertEmpty($settings['write'] ?? null);

        $schoolId = (string) Str::uuid();
        $roleId = '66331d50-266f-456a-9e06-f3285624d7ca';
        $actorId = (string) Str::uuid();
        $targetId = (string) Str::uuid();

        $fixtureCommitted = false;

        config(['database.connections.'.$alias => $settings]);

        try {
            $secondary = DB::connection($alias);

            $this->assertNotSame($primary, $secondary);
            $this->assertSame('pgsql', $secondary->getDriverName());
            $this->assertSame('shuleos_assessment_fk_test', $secondary->getDatabaseName());
            $this->assertSame('shuleos_assessment_fk_test', $secondary->selectOne('select current_database() as name')->name);
            $this->assertNotSame($primary->getPdo(), $secondary->getPdo());
            $this->assertNotSame(
                $primary->selectOne('select pg_backend_pid() as pid')->pid,
                $secondary->selectOne('select pg_backend_pid() as pid')->pid
            );

            $this->assertSame(0, $secondary->transactionLevel());
            $this->assertFalse($secondary->getPdo()->inTransaction());

            $secondary->statement("SET lock_timeout = '3s'");
            $secondary->statement("SET statement_timeout = '10s'");

            $this->assertSame(
                'read committed',
                $primary->selectOne('show transaction_isolation')->transaction_isolation
            );

            $permissions = $secondary->table('permissions')
                ->whereIn('permission_name', [
                    'access_administrator_portal',
                    'view_school_users',
                    'unlock_school_users',
                ])
                ->pluck('id', 'permission_name');

            $this->assertCount(3, $permissions);

            $sharedRole = $secondary->table('roles')
                ->where('id', $roleId)
                ->where('role_name', 'School Admin')
                ->whereNull('school_id')
                ->where('system_role', true)
                ->where('active', true)
                ->first();

            $this->assertNotNull($sharedRole);

            $sharedGrants = $secondary->table('role_permissions')
                ->where('role_id', $roleId)
                ->orderBy('id')
                ->get()
                ->map(fn ($row) => (array) $row)
                ->all();

            $committedPermissions = $secondary->table('role_permissions')
                ->where('role_id', $roleId)
                ->whereIn('permission_id', $permissions->values()->all())
                ->distinct()
                ->pluck('permission_id');

            $this->assertCount(3, $committedPermissions);

            $teacherRoleId = $secondary->table('roles')
                ->where('role_name', 'Teacher')
                ->whereNull('school_id')
                ->where('system_role', true)
                ->where('active', true)
                ->value('id');

            $this->assertNotNull($teacherRoleId);

            $secondary->transaction(function () use (
                $secondary,
                $suffix,
                $schoolId,
                $roleId,
                $actorId,
                $targetId,

                $teacherRoleId
            ): void {
                $this->assertTrue($secondary->table('schools')->insert([
                    'id' => $schoolId,
                    'school_name' => 'UL06 Boundary '.$suffix,
                    'school_code' => 'UL06-'.$suffix,
                    'short_name' => 'UL06 Boundary',
                    'active' => true,
                    'is_deleted' => false,
                    'lifecycle_state' => 'active',
                    'timezone' => 'Africa/Nairobi',
                    'locale' => 'en',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));

                foreach ([
                    [$actorId, $roleId, 'administrator', 0, null],
                    [$targetId, $teacherRoleId, 'teacher', 5, now()->addMinutes(15)],
                ] as [$id, $userRole, $name, $attempts, $lockedUntil]) {
                    $this->assertTrue($secondary->table('users')->insert([
                        'id' => $id,
                        'school_id' => $schoolId,
                        'role_id' => $userRole,
                        'username' => 'ul06-'.$name.'-'.$suffix,
                        'email' => 'ul06-'.$name.'-'.$suffix.'@example.test',
                        'password_hash' => bcrypt(Str::random(40)),
                        'first_name' => 'UL06',
                        'last_name' => $name,
                        'active' => true,
                        'is_deleted' => false,
                        'first_login' => false,
                        'auth_generation' => 1,
                        'failed_login_attempts' => $attempts,
                        'account_locked_until' => $lockedUntil,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]));
                }
            });

            $fixtureCommitted = true;

            $this->assertSame(0, $secondary->transactionLevel());
            $this->assertFalse($secondary->getPdo()->inTransaction());

            $actor = User::on($alias)->findOrFail($actorId);
            $primaryActor = User::on($primaryName)->findOrFail($actorId);
            $target = User::on($primaryName)->findOrFail($targetId);
            $secondaryTarget = User::on($alias)->findOrFail($targetId);

            $this->assertSame($primaryActor->getRawOriginal(), $actor->getRawOriginal());
            $this->assertSame($target->getRawOriginal(), $secondaryTarget->getRawOriginal());
            $this->assertSame($schoolId, $actor->school_id);
            $this->assertSame($schoolId, $target->school_id);
            $this->assertSame(5, (int) $target->failed_login_attempts);
            $this->assertNotNull($target->account_locked_until);
            $this->assertTrue($target->account_locked_until->isFuture());

            $access = app(AdministratorPortalAccessService::class);

            $this->assertFalse($access->scope($actor)['platform']);
            $this->assertTrue($access->has($actor, 'unlock_school_users'));

            $access->require($actor, 'unlock_school_users');

            $this->assertSame(
                $targetId,
                $access->user($actor, $targetId)->id
            );

            $before = $target->getRawOriginal();

            $primaryAuditCount = $primary->table('audit_logs')
                ->where('action', 'administrator_user_unlock')
                ->count();

            $secondaryAuditCount = $secondary->table('audit_logs')
                ->where('action', 'administrator_user_unlock')
                ->count();

            $this->assertSame($secondary, DB::connection($alias));

            $actor->setConnection($alias);

            $this->assertSame($alias, $actor->getConnectionName());
            $this->assertSame($secondary, $actor->getConnection());
            $this->assertSame($primary, DB::connection());
            $this->assertSame($primary, $target->getConnection());
            $this->assertNotSame($primary, $actor->getConnection());
            $this->assertNotSame($primary->getPdo(), $actor->getConnection()->getPdo());

            try {
                app(AdministratorUserService::class)->action(
                    $actor,
                    $targetId,
                    'unlock'
                );

                $this->fail('Unlock accepted a mismatched actor connection.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Unlock connection mismatch.', $exception->getMessage());
            }

            $this->assertSame($level, $primary->transactionLevel());
            $this->assertTrue($primary->getPdo()->inTransaction());
            $this->assertSame($before, $target->fresh()->getRawOriginal());
            $this->assertSame($before, $secondaryTarget->fresh()->getRawOriginal());

            $this->assertSame(
                $primaryAuditCount,
                $primary->table('audit_logs')
                    ->where('action', 'administrator_user_unlock')
                    ->count()
            );

            try {
                app(AdministratorAuditService::class)->record(
                    $actor,
                    'administrator_user_unlock',
                    'users',
                    $targetId,
                    ['failed_login_attempts' => 5],
                    ['failed_login_attempts' => 0],
                    $schoolId
                );

                $this->fail('Unlock audit accepted a mismatched model connection.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Unlock audit transaction mismatch.', $exception->getMessage());
            }

            $this->assertSame($before, $target->fresh()->getRawOriginal());
            $this->assertSame($before, $secondaryTarget->fresh()->getRawOriginal());

            $this->assertSame(
                $primaryAuditCount,
                $primary->table('audit_logs')
                    ->where('action', 'administrator_user_unlock')
                    ->count()
            );

            $this->assertSame(
                $secondaryAuditCount,
                $secondary->table('audit_logs')
                    ->where('action', 'administrator_user_unlock')
                    ->count()
            );

            $this->assertSame(0, $secondary->transactionLevel());
            $this->assertFalse($secondary->getPdo()->inTransaction());
        } finally {
            try {
                if ($fixtureCommitted) {
                    $this->assertSame('testing', app()->environment());
                    $this->assertSame('shuleos_assessment_fk_test', $secondary->selectOne('select current_database() as name')->name);
                    $this->assertSame(0, $secondary->transactionLevel());

                    $secondary->transaction(function () use (
                        $secondary,
                        $schoolId,
                        $actorId,
                        $targetId
                    ): void {
                        $userIds = [$actorId, $targetId];

                        $secondary->table('audit_logs')
                            ->where('school_id', $schoolId)
                            ->delete();

                        $secondary->table('authentication_sessions')
                            ->whereIn('user_id', $userIds)
                            ->delete();

                        $secondary->table('authentication_challenges')
                            ->whereIn('user_id', $userIds)
                            ->delete();

                        $secondary->table('user_roles')
                            ->whereIn('user_id', $userIds)
                            ->delete();

                        $secondary->table('users')
                            ->where('school_id', $schoolId)
                            ->whereIn('id', $userIds)
                            ->delete();

                        $secondary->table('schools')
                            ->where('id', $schoolId)
                            ->delete();
                    });

                    $this->assertFalse($secondary->table('schools')->where('id', $schoolId)->exists());
                    $this->assertSame(
                        (array) $sharedRole,
                        (array) $secondary->table('roles')->where('id', $roleId)->first()
                    );
                    $this->assertFalse($secondary->table('users')->whereIn('id', [$actorId, $targetId])->exists());
                    $this->assertSame(
                        $sharedGrants,
                        $secondary->table('role_permissions')
                            ->where('role_id', $roleId)
                            ->orderBy('id')
                            ->get()
                            ->map(fn ($row) => (array) $row)
                            ->all()
                    );
                    $this->assertFalse($secondary->table('audit_logs')->where('school_id', $schoolId)->exists());
                }
            } finally {
                DB::setDefaultConnection($primaryName);
                DB::purge($alias);
                config(['database.connections.'.$alias => null]);
            }
        }

        $this->assertSame($primary, DB::connection());
        $this->assertSame($level, $primary->transactionLevel());
        $this->assertTrue($primary->getPdo()->inTransaction());
        $this->assertFalse($primary->table('schools')->where('id', $schoolId)->exists());
        $this->assertFalse($primary->table('users')->whereIn('id', [$actorId, $targetId])->exists());
    }

    public function test_expired_account_lock_is_excluded_from_pending_user_actions(): void
    {
        $this->freezeSecond();

        $service = app(
            AdministratorPortalService::class
        );

        $admin = $this->user('admin');

        $before = (int) $service->dashboard($admin)['pending_user_actions'];

        $this->user('teacher')->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->subMinute(),
        ])->save();

        $this->assertSame(
            $before,
            (int) $service->dashboard($admin)['pending_user_actions']
        );
    }

    public function test_active_account_lock_is_included_in_pending_user_actions(): void
    {
        $this->freezeSecond();

        $service = app(
            AdministratorPortalService::class
        );

        $admin = $this->user('admin');

        $before = (int) $service->dashboard($admin)['pending_user_actions'];

        $this->user('teacher')->forceFill([
            'failed_login_attempts' => 5,
            'account_locked_until' => now()->addMinutes(15),
        ])->save();

        $this->assertSame(
            $before + 1,
            (int) $service->dashboard($admin)['pending_user_actions']
        );
    }

    public function test_br16_school_user_existence_is_not_disclosed_before_authentication(): void
    {
        $existing = $this->ids['teacher'];
        $missing = (string) Str::uuid();
        $this->assertNotSame($existing, $missing);
        $this->assertDatabaseHas('users', ['id' => $existing, 'is_deleted' => false]);
        $this->assertDatabaseMissing('users', ['id' => $missing]);
        $prefix = '/api/admin/users/';
        $expected = ['success' => false, 'message' => 'Unauthenticated.'];

        $anonymousExisting = $this->getJson($prefix.$existing)->assertUnauthorized()->assertExactJson($expected);
        $anonymousMissing = $this->getJson($prefix.$missing)->assertUnauthorized()->assertExactJson($expected);
        $this->assertSame($anonymousExisting->getContent(), $anonymousMissing->getContent());

        $this->grant('school_role', ['view_school_users']);
        $token = $this->batchBSchoolToken('admin');
        $parts = explode('.', $token);
        $this->assertCount(3, $parts);
        $this->assertNotSame('', $parts[2]);
        $signature = $parts[2];
        $parts[2] = ($signature[0] === 'A' ? 'B' : 'A').substr($signature, 1);
        $invalid = implode('.', $parts);
        $this->assertNotSame($token, $invalid);
        $this->assertSame(array_slice(explode('.', $token), 0, 2), array_slice(explode('.', $invalid), 0, 2));

        $invalidExisting = $this->withToken($invalid)->getJson($prefix.$existing)->assertUnauthorized()->assertExactJson($expected);
        $invalidMissing = $this->withToken($invalid)->getJson($prefix.$missing)->assertUnauthorized()->assertExactJson($expected);
        $this->assertSame($invalidExisting->getContent(), $invalidMissing->getContent());
        $this->assertSame($anonymousExisting->getContent(), $invalidExisting->getContent());

        $this->withToken($token)->getJson($prefix.$existing)->assertOk()
            ->assertJsonPath('success', true)->assertJsonPath('data.id', $existing)
            ->assertJsonPath('data.school_id', $this->ids['school']);
        $this->withToken($token)->getJson($prefix.$missing)->assertNotFound();
    }

    private function createSchoolRole(string $name): string
    {
        $id = (string) Str::uuid();

        DB::table('roles')->insert([
            'id' => $id,
            'role_name' => $name,
            'school_id' => $this->ids['school'],
            'system_role' => false,
            'active' => true,
            'created_at' => now(),
        ]);

        return $id;
    }

    private function ensurePermission(string $name): string
    {
        $id = DB::table('permissions')
            ->where('permission_name', $name)
            ->value('id');

        if ($id) {
            return (string) $id;
        }

        $id = (string) Str::uuid();

        DB::table('permissions')->insert([
            'id' => $id,
            'permission_name' => $name,
            'module_name' => 'administrator_portal',
            'created_at' => now(),
        ]);

        return $id;
    }

    private function grantPermissionToRoleId(
        string $roleId,
        string $permissionName
    ): void {
        $permissionId = $this->ensurePermission(
            $permissionName
        );

        DB::table('role_permissions')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'created_at' => now(),
        ]);
    }

    private function roleHasPermission(
        string $roleId,
        string $permissionName
    ): bool {
        return DB::table('role_permissions')
            ->join(
                'permissions',
                'permissions.id',
                '=',
                'role_permissions.permission_id'
            )
            ->where(
                'role_permissions.role_id',
                $roleId
            )
            ->where(
                'permissions.permission_name',
                $permissionName
            )
            ->exists();
    }

    private function makeUser(string $user, ?string $school, string $role): void
    {
        User::create(['id' => $this->ids[$user], 'school_id' => $school !== null ? $this->ids[$school] : null, 'role_id' => $this->ids[$role], 'username' => $user.'-'.Str::random(6), 'password_hash' => bcrypt('password'), 'first_name' => Str::headline($user), 'last_name' => 'User', 'active' => true, 'first_login' => false, 'auth_generation' => 1]);
    }

    private function grant(string $role, array $names): void
    {
        foreach ($names as $name) {
            $permission = DB::table('permissions')->where('permission_name', $name)->value('id');
            if (! $permission) {
                $permission = (string) Str::uuid();
                DB::table('permissions')->insert(['id' => $permission, 'permission_name' => $name, 'module_name' => 'administrator_portal', 'created_at' => now()]);
            }
            DB::table('role_permissions')->insertOrIgnore(['id' => (string) Str::uuid(), 'role_id' => $this->ids[$role], 'permission_id' => $permission, 'created_at' => now()]);
        }
    }

    public function test_br11_platform_jwt_cannot_access_school_business_routes(): void
    {
        $schoolToken = $this->batchBSchoolToken('admin');
        $this->batchBAssertDashboard($schoolToken, 'school');
        $this->withToken($schoolToken)->getJson('/api/school/office')->assertForbidden();

        $secretaryRole = DB::table('roles')->where('role_name', 'School Secretary')->whereNull('school_id')->value('id');
        $this->assertNotNull($secretaryRole);
        $this->ids['secretary_role'] = (string) $secretaryRole;
        $this->ids['secretary'] = (string) Str::uuid();
        $this->grant('secretary_role', ['access_school_office', 'view_school_office_summary']);
        $this->makeUser('secretary', 'school', 'secretary_role');
        $this->assertEqualsCanonicalizing(
            ['access_school_office', 'view_school_office_summary'],
            app(AuthContextService::class)->permissionNames($this->user('secretary'))->all()
        );
        $secretaryToken = $this->batchBSchoolToken('secretary');
        $this->withToken($secretaryToken)->getJson('/api/school/office')->assertOk()
            ->assertJsonPath('data.school_id', $this->ids['school'])
            ->assertJsonPath('data.role', 'School Secretary')
            ->assertJsonPath('data.business_forms_available', false);
        $this->batchBAssertUser($schoolToken, 'admin');

        $ownerRole = DB::table('roles')->where('role_name', 'Platform Owner')->whereNull('school_id')->value('id');
        $this->assertNotNull($ownerRole);
        $this->ids['platform_role'] = (string) $ownerRole;
        $this->grant('platform_role', ['access_administrator_portal', 'access_platform_administration', 'view_platform_dashboard']);
        $owner = $this->user('platform');
        $owner->forceFill([
            'role_id' => $ownerRole,
            'email' => 'batch-b-owner-'.Str::uuid().'@example.test',
            'password_hash' => bcrypt('Correct#Platform99'),
            'first_login' => false,
            'temporary_password' => false,
            'temporary_password_expires_at' => null,
            'force_password_reset_at' => null,
            'mfa_enabled' => true,
        ])->saveOrFail();
        $token = $this->issuePlatformBusinessToken($owner->fresh(), 'Correct#Platform99');
        $this->batchBAssertSubject($token, $owner);
        $this->withToken($token)->getJson('/api/admin/dashboard/platform')->assertOk()->assertJsonPath('data.scope', 'platform');

        foreach (['/api/admin/dashboard/school', '/api/school/office', '/api/admin/users/'.$this->ids['admin']] as $endpoint) {
            $this->withToken($token)->getJson($endpoint)->assertForbidden()
                ->assertExactJson(['success' => false, 'message' => 'School context not found.']);
        }
        $this->withToken($token)->getJson('/api/admin/dashboard/platform')->assertOk();
    }

    public function test_br14_spoofed_school_id_cannot_replace_authoritative_tenant(): void
    {
        $token = $this->batchBSchoolToken('admin');
        $otherToken = $this->batchBSchoolToken('other_admin');
        $this->batchBAssertDashboard($otherToken, 'other_school');
        $this->batchBAssertDashboard($token, 'school');
        $query = '?school_id='.$this->ids['other_school'];
        $this->batchBAssertDashboard($token, 'school', $query);
        $this->batchBAssertUser($token, 'admin', $query);
        $this->assertSame($this->ids['school'], request()->attributes->get('tenant_school_id'));
        $this->assertTrue(request()->attributes->get('client_supplied_school_id'));
        $this->assertSame($this->ids['school'], request()->input('school_id'));
    }

    public function test_br14_spoofed_school_id_cannot_expose_foreign_user(): void
    {
        $token = $this->batchBSchoolToken('admin');
        $otherToken = $this->batchBSchoolToken('other_admin');
        $this->batchBAssertUser($otherToken, 'other_admin');
        $this->batchBAssertUser($token, 'admin');
        $endpoint = '/api/admin/users/'.$this->ids['other_admin'];
        $this->withToken($token)->getJson($endpoint)->assertNotFound();
        $this->withToken($token)->getJson($endpoint.'?school_id='.$this->ids['other_school'])->assertNotFound()
            ->assertJsonMissingPath('data.id');
        $this->batchBAssertUser($token, 'admin');
    }

    public function test_br15_privileged_guard_cannot_elevate_jwt_identity(): void
    {
        [$admin, $teacher] = $this->batchBPermissionPair();
        $adminToken = $this->batchBSchoolToken('admin');
        $teacherToken = $this->batchBSchoolToken('teacher');
        $this->batchBAssertUser($adminToken, 'admin');
        $endpoint = '/api/admin/users/'.$admin->id;
        $this->withToken($teacherToken)->getJson($endpoint)->assertForbidden()
            ->assertExactJson(['success' => false, 'message' => 'Forbidden.']);
        $this->actingAs($admin, 'web');
        $this->assertAuthenticatedAs($admin, 'web');
        $this->withToken($teacherToken)->getJson($endpoint)->assertForbidden()
            ->assertExactJson(['success' => false, 'message' => 'Forbidden.']);
        $this->batchBAssertIdentity($teacher);
    }

    public function test_br15_unprivileged_guard_cannot_override_privileged_jwt(): void
    {
        [$admin, $teacher] = $this->batchBPermissionPair();
        $teacherToken = $this->batchBSchoolToken('teacher');
        $adminToken = $this->batchBSchoolToken('admin');
        $this->withToken($teacherToken)->getJson('/api/admin/users/'.$admin->id)->assertForbidden();
        $this->batchBAssertUser($adminToken, 'admin');
        $this->actingAs($teacher, 'web');
        $this->assertAuthenticatedAs($teacher, 'web');
        $this->batchBAssertUser($adminToken, 'admin');
        $this->batchBAssertIdentity($admin);
    }

    public function test_br15_foreign_guard_cannot_replace_jwt_tenant(): void
    {
        $admin = $this->user('admin');
        $other = $this->user('other_admin');
        $this->assertNotSame($admin->school_id, $other->school_id);
        $token = $this->batchBSchoolToken('admin');
        $otherToken = $this->batchBSchoolToken('other_admin');
        $this->batchBAssertUser($otherToken, 'other_admin');
        $this->batchBAssertUser($token, 'admin');
        $this->actingAs($other, 'web');
        $this->assertAuthenticatedAs($other, 'web');
        $this->batchBAssertDashboard($token, 'school');
        $this->batchBAssertIdentity($admin);
        $this->actingAs($other, 'web');
        $this->assertAuthenticatedAs($other, 'web');
        $this->withToken($token)->getJson('/api/admin/users/'.$other->id)->assertNotFound();
        $this->batchBAssertIdentity($admin);
    }

    private function batchBSchoolToken(string $key): string
    {
        $module = config('module_permissions.admin');
        $this->assertIsString($module);
        $this->grant('school_role', [$module, 'view_admin_dashboard']);
        $user = $this->user($key);
        $response = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => 'password',
            'school_code' => DB::table('schools')->where('id', $user->school_id)->value('school_code'),
        ])->assertOk()->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.school.id', $user->school_id);
        $token = $response->json('data.token');
        $this->assertIsString($token);
        $this->batchBAssertSubject($token, $user);

        return $token;
    }

    private function batchBAssertSubject(string $token, User $user): void
    {
        $segments = explode('.', $token);
        $this->assertCount(3, $segments);
        $claims = json_decode(base64_decode(strtr($segments[1], '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((string) $user->id, $claims['sub']);
    }

    private function batchBAssertDashboard(string $token, string $school, string $query = ''): void
    {
        $this->withToken($token)->getJson('/api/admin/dashboard/school'.$query)->assertOk()
            ->assertJsonPath('data.scope', 'school')
            ->assertJsonPath('data.school.id', $this->ids[$school]);
    }

    private function batchBAssertUser(string $token, string $key, string $query = ''): void
    {
        $user = $this->user($key);
        $this->withToken($token)->getJson('/api/admin/users/'.$user->id.$query)->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.school_id', $user->school_id);
    }

    private function batchBPermissionPair(): array
    {
        $module = config('module_permissions.admin');
        $this->assertIsString($module);
        $this->assertNotSame('view_school_users', $module);
        $this->grant('school_role', [$module, 'view_school_users']);
        $this->grant('teacher_role', [$module]);
        DB::table('role_permissions')->where('role_id', $this->ids['teacher_role'])
            ->where('permission_id', $this->ensurePermission('view_school_users'))->delete();
        $admin = $this->user('admin');
        $teacher = $this->user('teacher');
        $context = app(AuthContextService::class);
        $this->assertSame($admin->school_id, $teacher->school_id);
        $this->assertTrue($context->hasPermission($admin, 'view_school_users'));
        $this->assertTrue($context->hasPermission($teacher, $module));
        $this->assertFalse($context->hasPermission($teacher, 'view_school_users'));

        return [$admin, $teacher];
    }

    private function batchBAssertIdentity(User $user): void
    {
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame($user->id, request()->user()->id);
        $this->assertSame($user->school_id, request()->attributes->get('tenant_school_id'));
    }

    private function user(string $key): User
    {
        return User::with('role')->findOrFail($this->ids[$key]);
    }
}

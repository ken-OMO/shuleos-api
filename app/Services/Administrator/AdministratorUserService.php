<?php

namespace App\Services\Administrator;

use App\Models\Role;
use App\Models\User;
use App\Services\Auth\AuthContextService;
use App\Services\Auth\SchoolStaffRolePolicy;
use App\Services\School\SchoolBusinessWriteAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdministratorUserService
{
    public function __construct(
        private AdministratorPortalAccessService $access,
        private AdministratorAuditService $audit,
        private AuthContextService $authContext
    ) {}

    public function index(User $actor, array $filters)
    {
        $scope = $this->access->require($actor, 'view_school_users');

        return User::query()->where('school_id', $scope['school_id'])->where('is_deleted', false)->with('role:id,role_name')
            ->when($filters['role'] ?? null, fn ($q, $role) => $q->whereHas('role', fn ($r) => $r->where('role_name', $role)))
            ->when(isset($filters['status']), fn ($q) => match ($filters['status']) {
                'active' => $q->where('active', true), 'suspended' => $q->where('active', false), 'locked' => $q->where('account_locked_until', '>', now()), default => $q
            })
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($x) => $x->whereRaw('LOWER(username) LIKE ?', ['%'.strtolower($search).'%'])->orWhereRaw('LOWER(email) LIKE ?', ['%'.strtolower($search).'%'])->orWhereRaw('LOWER(first_name) LIKE ?', ['%'.strtolower($search).'%'])->orWhereRaw('LOWER(last_name) LIKE ?', ['%'.strtolower($search).'%'])))
            ->orderBy('first_name')->paginate(min((int) ($filters['per_page'] ?? 25), 100));
    }

    public function find(User $actor, string $id): User
    {
        $this->access->require($actor, 'view_school_users');

        return $this->access->user($actor, $id);
    }

    public function create(User $actor, array $data): User
    {
        $scope = $this->access->require($actor, 'create_school_users');
        $role = $this->role($actor, $data['role_id']);
        $duplicate = User::where('username', $data['username'])
            ->when(filled($data['email'] ?? null), fn ($query) => $query->orWhere('email', $data['email']))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['identity' => 'A user with this username or email already exists.']);
        }

        return DB::transaction(function () use ($actor, $scope, $role, $data) {
            $user = User::create([
                'id' => (string) Str::uuid(), 'school_id' => $scope['school_id'], 'role_id' => $role->id,
                'username' => trim($data['username']), 'email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null,
                'first_name' => strip_tags($data['first_name']), 'middle_name' => isset($data['middle_name']) ? strip_tags($data['middle_name']) : null,
                'last_name' => strip_tags($data['last_name']), 'password_hash' => Hash::make(Str::random(64)),
                'active' => false, 'first_login' => true, 'force_password_reset_at' => now(), 'auth_generation' => 1,
            ]);
            if (! $user->fresh()) {
                throw new \RuntimeException('Administrator user creation was not persisted.');
            }
            $this->audit->record($actor, 'administrator_user_created', 'users', $user->id, [], ['role_id' => $role->id, 'active' => false]);

            return $user->load('role:id,role_name');
        });
    }

    public function update(User $actor, string $id, array $data): User
    {
        return DB::transaction(function () use ($actor, $id, $data): User {
            $this->access->require($actor, 'update_school_users');
            $target = $this->lockTarget($this->access->user($actor, $id));
            if ($target->requires_school_code && (array_key_exists('email', $data) || array_key_exists('username', $data))) {
                throw ValidationException::withMessages(['identity' => 'Invited email identities cannot be changed through profile updates.']);
            }

            if (isset($data['role_id'])) {
                $this->role($actor, $data['role_id']);
            }
            $allowed = ['role_id', 'username', 'first_name', 'middle_name', 'last_name', 'email', 'phone'];
            $old = $target->only($allowed);
            $this->persistUserMutation($target, collect($data)->only($allowed)->map(fn ($value) => is_string($value) ? strip_tags($value) : $value)->all());
            $this->audit->record($actor, 'administrator_user_updated', 'users', $target->id, $old, $target->only($allowed));

            return $target->load('role:id,role_name');
        });
    }

    public function action(User $actor, string $id, string $action, array $details = []): User
    {
        $permission = match ($action) {
            'activate' => 'activate_school_users', 'suspend' => 'suspend_school_users', 'unlock' => 'unlock_school_users', 'force-password-reset' => 'force_school_user_password_reset', 'revoke-sessions' => 'revoke_school_user_sessions', 'revoke-devices' => 'revoke_school_user_devices', default => throw new AuthorizationException('Unsupported user action.')
        };
        $this->access->require($actor, $permission);
        $target = $this->access->user($actor, $id);
        if ($action === 'suspend') {
            return app(SchoolBusinessWriteAccess::class)->run((string) $target->school_id, function () use ($actor, $target, $details): User {
                $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
                $this->access->require($actor, 'suspend_school_users');
                $this->access->user($actor, $target->id);

                $target = User::query()->where('school_id', $target->school_id)
                    ->where('is_deleted', false)->lockForUpdate()->findOrFail($target->id);
                abort_if($target->id === $actor->id, 409, 'Administrators cannot suspend their own account.');
                abort_unless($target->active && ! $target->suspended_at, 409, 'This account is already inactive.');
                $this->assertNotLastAdministrator($actor, $target);

                $this->persistUserMutation($target, ['active' => false, 'suspended_at' => now(), 'auth_generation' => $target->auth_generation + 1]);
                $this->audit->record($actor, 'administrator_user_suspend', 'users', $target->id,
                    ['active' => true], ['active' => false, 'action' => 'suspend', ...$details], (string) $target->school_id);

                return $target->fresh()->load('role:id,role_name');
            });
        } elseif ($action === 'unlock') {
            $connection = DB::connection();

            if (
                $connection->getDriverName() !== 'pgsql'
                || (new User)->getConnection() !== $connection
                || $actor->getConnection() !== $connection
                || $target->getConnection() !== $connection
            ) {
                throw new \RuntimeException('Unlock connection mismatch.');
            }

            return $connection->transaction(function () use ($actor, $target, $connection): User {
                $pdo = $connection->getPdo();
                $level = $connection->transactionLevel();

                $assertConnection = static function () use ($connection, $pdo, $level): void {
                    if (
                        DB::connection() !== $connection
                        || (new User)->getConnection() !== $connection
                        || $connection->getPdo() !== $pdo
                        || ! $pdo->inTransaction()
                        || $level < 1
                        || $connection->transactionLevel() !== $level
                    ) {
                        throw new \RuntimeException('Unlock transaction binding lost.');
                    }
                };

                $assertConnection();
                $isolation = $connection->selectOne('SHOW transaction_isolation', [], false);
                if ($isolation->transaction_isolation !== 'read committed') {
                    throw new \RuntimeException('Unlock requires read committed isolation.');
                }

                // Protect the school lifecycle and all authorization grants until commit.
                $connection->table('schools')->where('id', $target->school_id)->sharedLock()->first();

                $lockedUsers = User::on($connection->getName())
                    ->useWritePdo()
                    ->where('school_id', $target->school_id)
                    ->where('is_deleted', false)
                    ->whereIn('id', [$actor->id, $target->id])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $actor = $lockedUsers->get($actor->id);
                abort_unless($actor instanceof User, 403);

                // Include absent grants; do not wait for grant writers while holding user locks.
                $connection->statement('LOCK TABLE permissions, role_permissions, roles, user_roles IN SHARE MODE NOWAIT');
                $assertConnection();
                $this->access->require($actor, 'unlock_school_users');

                $target = $this->access->user($actor, $target->id);

                $lockedTarget = $lockedUsers->get($target->id);
                abort_unless($lockedTarget instanceof User, 404);

                $before = [
                    'failed_login_attempts' => (int) $lockedTarget->failed_login_attempts,
                    'account_locked_until' => $lockedTarget->account_locked_until?->toISOString(),
                ];

                $assertConnection();

                if (
                    $actor->getConnection() !== $connection
                    || $lockedTarget->getConnection() !== $connection
                ) {
                    throw new \RuntimeException('Unlock model connection mismatch.');
                }

                if ($lockedTarget->forceFill([
                    'failed_login_attempts' => 0,
                    'account_locked_until' => null,
                ])->save() !== true) {
                    throw new \RuntimeException('Account unlock persistence failed.');
                }

                $assertConnection();

                $persisted = User::on($connection->getName())
                    ->useWritePdo()
                    ->whereKey($lockedTarget->id)
                    ->where('school_id', $lockedTarget->school_id)
                    ->where('is_deleted', false)
                    ->firstOrFail();

                if (
                    $persisted->failed_login_attempts === null
                    || (int) $persisted->failed_login_attempts !== 0
                    || $persisted->account_locked_until !== null
                ) {
                    throw new \RuntimeException('Account unlock state verification failed.');
                }

                $assertConnection();

                $this->audit->record(
                    $actor,
                    'administrator_user_unlock',
                    'users',
                    $lockedTarget->id,
                    $before,
                    [
                        'action' => 'unlock',
                        'failed_login_attempts' => 0,
                        'account_locked_until' => null,
                    ],
                    (string) $lockedTarget->school_id
                );

                $assertConnection();

                $result = $persisted->load('role:id,role_name');

                $assertConnection();

                return $result;
            }, 3);
        }

        return DB::transaction(function () use ($actor, $target, $action): User {
            $target = $this->lockTarget($target);
            match ($action) {
                'activate' => $this->persistUserMutation($target, ['active' => true, 'suspended_at' => null]),
                'force-password-reset' => $this->persistUserMutation($target, [
                    'force_password_reset_at' => now(), 'first_login' => true, 'auth_generation' => $target->auth_generation + 1,
                ]),
                'revoke-sessions' => $this->persistUserMutation($target, ['auth_generation' => $target->auth_generation + 1]),
                'revoke-devices' => $this->revokeDevices($target),
            };
            $this->audit->record($actor, 'administrator_user_'.$action, 'users', $target->id, [], ['action' => $action]);

            return $target->load('role:id,role_name');
        });
    }

    private function lockTarget(User $target): User
    {
        return User::query()->where('school_id', $target->school_id)
            ->where('is_deleted', false)->lockForUpdate()->findOrFail($target->id);
    }

    private function persistUserMutation(User $target, array $attributes): void
    {
        $target->fill($attributes);
        $expected = $target->getDirty();
        if (! $target->save()) {
            throw new \RuntimeException('Administrator user mutation failed.');
        }
        $target->refresh();
        foreach ($expected as $key => $value) {
            if ($target->getRawOriginal($key) !== $value) {
                throw new \RuntimeException('Administrator user mutation was not persisted.');
            }
        }
    }

    public function assignSecondaryRole(User $actor, string $userId, string $roleId): User
    {
        return $this->changeSecondaryRole($actor, $userId, $roleId, true);
    }

    public function revokeSecondaryRole(User $actor, string $userId, string $roleId): User
    {
        return $this->changeSecondaryRole($actor, $userId, $roleId, false);
    }

    private function changeSecondaryRole(
        User $actor,
        string $userId,
        string $roleId,
        bool $assign
    ): User {
        return DB::transaction(function () use ($actor, $userId, $roleId, $assign) {
            $scope = $this->access->require($actor, 'update_school_users');
            $this->access->require($actor, 'assign_school_permissions');

            if ($scope['platform'] || ! $scope['school_id']) {
                throw new AuthorizationException('A school administrator is required for school role delegation.');
            }

            $target = User::query()
                ->whereKey($userId)
                ->where('school_id', $scope['school_id'])
                ->where('is_deleted', false)
                ->lockForUpdate()->firstOrFail();

            // Apply the existing target-account restrictions as well.
            $this->access->user($actor, $userId);

            $role = Role::query()
                ->whereKey($roleId)
                ->where('school_id', $scope['school_id'])
                ->where('system_role', false)
                ->lockForUpdate()->firstOrFail();

            if ($assign) {
                abort_unless($role->active, 422, 'Inactive roles cannot be assigned.');
                $this->role($actor, $roleId);
            }

            abort_if(
                $target->role_id === $role->id,
                422,
                'Primary roles cannot be changed through secondary role delegation.'
            );

            $query = DB::table('user_roles')
                ->where('user_id', $target->id)
                ->where('role_id', $role->id);
            $exists = $query->exists();

            if ($exists === $assign) {
                return $target->load('role:id,role_name');
            }

            if ($assign) {
                DB::table('user_roles')->insert([
                    'user_id' => $target->id,
                    'role_id' => $role->id,
                ]);
            } else {
                $query->delete();
                $target->update([
                    'auth_generation' => (int) $target->auth_generation + 1,
                ]);
            }

            $this->audit->record(
                $actor,
                $assign ? 'administrator_secondary_role_assigned' : 'administrator_secondary_role_revoked',
                'users',
                $target->id,
                ['role_id' => $role->id, 'assigned' => $exists],
                ['role_id' => $role->id, 'assigned' => $assign]
            );

            return $target->fresh()->load('role:id,role_name');
        });
    }

    public function invitationRole(User $actor, string $roleId): Role
    {
        $scope = $this->access->require($actor, 'create_school_users');
        $this->access->require($actor, 'activate_school_users');
        if ($scope['platform'] || ! in_array($scope['role_key'], ['school_admin', 'administrator', 'director', 'school_owner'], true)) {
            throw new AuthorizationException('School administrator invitation authority is required.');
        }

        return $this->role($actor, $roleId, true);
    }

    private function role(User $actor, string $roleId, bool $invitation = false): Role
    {
        $scope = $this->access->scope($actor);
        $role = Role::whereKey($roleId)->where('active', true)->where(fn ($q) => $q->whereNull('school_id')->orWhere('school_id', $scope['school_id']))->firstOrFail();
        $platform = in_array($this->access->normalize($role->role_name), ['platform_owner', 'platform_super_administrator'], true);
        if ($platform && ! $scope['platform']) {
            throw new AuthorizationException('School administrators cannot assign platform roles.');
        }
        if ($invitation && $role->school_id === null && $role->system_role
            && in_array($role->role_name, ['Headteacher', 'School Secretary'], true)) {
            $approved = $role->role_name === 'Headteacher'
                ? array_merge(SchoolStaffRolePolicy::HEADTEACHER, $this->authContext->permissionNames($actor)->all())
                : SchoolStaffRolePolicy::OFFICE;
            $grants = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->where('role_id', $role->id)->pluck('permission_name')->filter(fn ($name) => SchoolStaffRolePolicy::allows($role->role_name, $name))->all();
            if (array_diff($grants, $approved) === []) {
                return $role;
            }
            throw new AuthorizationException('Unreviewed staff preset permissions cannot be delegated.');
        }
        $actorPermissionNames = $this->authContext
            ->permissionNames($actor)
            ->all();

        // Delegating the reviewed global Teacher preset is distinct from personally
        // holding teaching permissions. This exception applies only to invitations.
        // An unreviewed extra permission still fails the existing subset check below.
        if ($invitation && $role->school_id === null && $role->system_role && $role->role_name === 'Teacher') {
            $actorPermissionNames = array_merge($actorPermissionNames, [
                'access_teacher_portal',
                'submit_teacher_duty_reports',
                'view_own_teacher_assignments',
                'view_teacher_analytics',
                'view_teacher_classes',
                'view_teacher_dashboard',
                'view_teacher_learners',
                'submit_own_schemes',
                'withdraw_own_scheme_submission',
                'submit_own_lesson_plans',
                'withdraw_own_lesson_plan_submission',
                'submit_own_lesson_notes',
                'withdraw_own_lesson_note_submission',
                'submit_own_records_of_work',
                'withdraw_own_record_of_work_submission',
                'view_own_workflow_history',
                'submit_mark_entry_batches',
                'request_mark_corrections',
                'use_teacher_offline_sync',
                'resolve_own_sync_conflicts',
                'upload_teacher_portal_files',
                'download_teacher_portal_files',
                'manage_own_profile_image',
                'manage_own_push_devices',
                'view_own_push_delivery_status',
            ]);
        }

        $outside = DB::table('role_permissions')
            ->join(
                'permissions',
                'permissions.id',
                '=',
                'role_permissions.permission_id'
            )
            ->where('role_permissions.role_id', $role->id)
            ->whereNotIn(
                'permissions.permission_name',
                $actorPermissionNames
            )
            ->exists();
        if ($outside && ! $scope['platform']) {
            throw new AuthorizationException('Administrators cannot assign a role with permissions they do not possess.');
        }

        return $role;
    }

    private function assertNotLastAdministrator(User $actor, User $target): void
    {
        if (! in_array($this->access->normalize($target->role?->role_name), ['school_admin', 'administrator', 'director', 'school_owner'], true)) {
            return;
        }
        $count = User::where('school_id', $actor->school_id)->where('active', true)->where('is_deleted', false)->whereHas('role', fn ($q) => $q->where('active', true)->whereIn('role_name', ['School Admin', 'Administrator', 'Director', 'School Owner']))->count();
        abort_if($count <= 1, 409, 'The last active school administrator cannot be suspended.');
    }

    private function revokeDevices(User $target): void
    {
        foreach (['parent_portal_devices', 'teacher_portal_devices', 'learner_portal_devices', 'leadership_portal_devices'] as $table) {
            if (DB::getSchemaBuilder()->hasTable($table)) {
                $devices = DB::table($table)->where('school_id', $target->school_id)->where('user_id', $target->id);
                $ids = (clone $devices)->orderBy('id')->lockForUpdate()->pluck('id');
                if ($ids->isNotEmpty() && $devices->whereIn('id', $ids)
                    ->update(['push_token_encrypted' => null, 'push_enabled' => false, 'revoked_at' => now(), 'updated_at' => now()]) !== $ids->count()) {
                    throw new \RuntimeException('Administrator device revocation was not persisted.');
                }
            }
        }
    }
}

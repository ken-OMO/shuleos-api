<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\SchoolBusinessTestDatabase;
use Tests\TestCase;

class PlatformSessionIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUpTraits()
    {
        SchoolBusinessTestDatabase::assertIsolated();

        return parent::setUpTraits();
    }

    public function test_platform_fingerprints_are_unique_across_accounts_and_revocation_states(): void
    {
        $first = $this->user(false);
        $second = $this->user(false);
        $hash = hash('sha256', Str::random(64));
        $id = $this->createSessionFixture($first, $hash, true);
        $this->assertUniqueViolation(fn () => $this->createSessionFixture($first, $hash));
        $this->assertUniqueViolation(fn () => $this->createSessionFixture($second, $hash));
        $other = $this->createSessionFixture($second, hash('sha256', Str::random(64)));
        $this->assertDatabaseHas('authentication_sessions', ['id' => $id, 'token_jti_hash' => $hash]);
        $this->assertDatabaseHas('authentication_sessions', ['id' => $other]);
    }

    public function test_nullable_and_school_fingerprints_remain_compatible(): void
    {
        $platform = $this->user(false);
        $school = $this->user(true);
        $hash = hash('sha256', Str::random(64));
        $ids = [
            $this->createSessionFixture($platform, null),
            $this->createSessionFixture($platform, null),
            $this->createSessionFixture($platform, $hash),
            $this->createSessionFixture($school, $hash),
            $this->createSessionFixture($school, $hash),
        ];
        foreach ($ids as $id) {
            $this->assertDatabaseHas('authentication_sessions', ['id' => $id]);
        }
    }

    public function test_conflicting_rotation_preserves_original_fingerprint(): void
    {
        $user = $this->user(false);
        $first = hash('sha256', Str::random(64));
        $second = hash('sha256', Str::random(64));
        $this->createSessionFixture($user, $first);
        $id = $this->createSessionFixture($user, $second);
        $this->assertUniqueViolation(fn () => DB::table('authentication_sessions')->where('id', $id)->update(['token_jti_hash' => $first]));
        $this->assertDatabaseHas('authentication_sessions', ['id' => $id, 'token_jti_hash' => $second]);
        $replacement = hash('sha256', Str::random(64));
        $this->assertSame(1, DB::table('authentication_sessions')->where('id', $id)->update(['token_jti_hash' => $replacement]));
        $this->assertDatabaseHas('authentication_sessions', ['id' => $id, 'token_jti_hash' => $replacement]);
    }

    public function test_migration_rejects_existing_duplicates_without_removing_rows(): void
    {
        $user = $this->user(false);
        $hash = hash('sha256', Str::random(64));
        $this->createSessionFixture($user, $hash);
        $level = DB::transactionLevel();
        $this->assertGreaterThan(0, $level);
        DB::beginTransaction();
        try {
            DB::statement('DROP INDEX auth_sessions_platform_jti_unique');
            $duplicate = $this->createSessionFixture($user, $hash);
            $migration = require database_path('migrations/2026_11_27_210000_enforce_platform_session_fingerprint_uniqueness.php');
            try {
                DB::transaction(fn () => $migration->up());
                $this->fail('Migration accepted duplicate fingerprints.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Duplicate platform session fingerprints prevent migration.', $exception->getMessage());
            }
            $this->assertDatabaseHas('authentication_sessions', ['id' => $duplicate]);
            $this->assertSame(2, DB::table('authentication_sessions')->where('token_jti_hash', $hash)->count());
        } finally {
            DB::rollBack($level);
        }
        $this->assertSame($level, DB::transactionLevel());
        $this->assertUniqueViolation(fn () => $this->createSessionFixture($user, $hash));
    }

    private function assertUniqueViolation(callable $write): void
    {
        $level = DB::transactionLevel();
        $this->assertGreaterThan(0, $level);
        try {
            DB::transaction($write);
            $this->fail('Expected PostgreSQL unique violation.');
        } catch (QueryException $exception) {
            $this->assertSame('23505', (string) $exception->getCode());
            $this->assertStringContainsString('auth_sessions_platform_jti_unique', $exception->getMessage());
        }
        $this->assertSame($level, DB::transactionLevel());
    }

    private function createSessionFixture(User $user, ?string $hash, bool $revoked = false): string
    {
        $id = (string) Str::uuid();
        DB::table('authentication_sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'school_id' => $user->school_id,
            'token_jti_hash' => $hash,
            'authenticated_at' => now(),
            'revoked_at' => $revoked ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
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

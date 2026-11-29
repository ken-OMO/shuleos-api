<?php

namespace Tests\Feature;

use App\Console\Commands\BootstrapPlatformOwner;
use App\Services\Platform\PlatformOwnerBootstrapService;
use App\Services\Platform\PlatformOwnerPasswordRecovery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\SchoolBusinessTestDatabase;
use Tests\TestCase;

class PlatformOwnerBootstrapTest extends TestCase
{
    use DatabaseTransactions;

    private string $platformRoleId;

    protected function setUpTraits()
    {
        SchoolBusinessTestDatabase::assertIsolated();

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $roleId = DB::table('roles')
            ->where(
                'role_name',
                'Platform Owner'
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
                'Required migrated Platform Owner role was not found.'
            );
        }

        $this->platformRoleId = (string) $roleId;

        /*
         * These tests exercise first-bootstrap behavior.
         * Ensure no root owner exists inside the transaction.
         */
        DB::table('users')
            ->where(
                'role_id',
                $this->platformRoleId
            )
            ->delete();
    }

    public function test_service_bootstraps_single_school_less_platform_owner(): void
    {
        $password = 'VeryStrong#Platform9';

        $user = app(
            PlatformOwnerBootstrapService::class
        )->bootstrap(
            [
                'email' => 'OWNER@EXAMPLE.TEST',
                'username' => 'Platform.Owner',
                'first_name' => 'Platform',
                'last_name' => 'Owner',
            ],
            $password
        );

        $this->assertNull(
            $user->school_id
        );

        $this->assertSame(
            $this->platformRoleId,
            (string) $user->role_id
        );

        $this->assertSame(
            'platform.owner',
            $user->username
        );

        $this->assertSame(
            'owner@example.test',
            $user->email
        );

        $this->assertTrue(
            $user->active
        );

        $this->assertTrue(
            $user->first_login
        );

        $this->assertTrue(
            $user->temporary_password
        );

        $this->assertNotNull(
            $user->temporary_password_expires_at
        );

        $this->assertNotNull(
            $user->force_password_reset_at
        );

        $this->assertNull(
            $user->email_verified_at
        );

        $this->assertNull(
            $user->activated_at
        );

        $this->assertSame(
            1,
            (int) $user->auth_generation
        );

        $this->assertTrue(
            Hash::check(
                $password,
                $user->password_hash
            )
        );

        $this->assertDatabaseHas(
            'audit_logs',
            [
                'user_id' => $user->id,
                'action' => 'platform_owner_bootstrapped',
                'school_id' => null,
            ]
        );
    }

    public function test_recovery_replaces_the_existing_owner_credentials(): void
    {
        $owner = app(PlatformOwnerBootstrapService::class)->bootstrap([
            'email' => 'owner@example.test',
            'username' => 'platform.owner',
            'first_name' => 'Platform',
            'last_name' => 'Owner',
        ], 'Bootstrap#Password9');

        app(PlatformOwnerPasswordRecovery::class)->recover($owner->email, 'Recovery#Password9');

        $owner->refresh();
        $this->assertTrue(Hash::check('Recovery#Password9', $owner->password_hash));
        $this->assertFalse(Hash::check('Bootstrap#Password9', $owner->password_hash));
        $this->assertTrue($owner->temporary_password);
        $this->assertTrue($owner->first_login);
        $this->assertSame(2, (int) $owner->auth_generation);
        $this->assertDatabaseHas('audit_logs', [
            'record_id' => $owner->id,
            'action' => 'platform_owner_password_recovered',
        ]);
    }

    public function test_auth010_owner_bootstrap_rolls_back_on_mandatory_audit_failure(): void
    {
        $disk = Storage::fake('local');
        DB::statement("ALTER TABLE public.audit_logs ADD CONSTRAINT auth010_reject_bootstrap CHECK (action <> 'platform_owner_bootstrapped') NOT VALID");

        try {
            app(PlatformOwnerBootstrapService::class)->bootstrap([
                'email' => 'auth010-bootstrap@example.test', 'username' => 'auth010-bootstrap',
                'first_name' => 'Platform', 'last_name' => 'Owner',
            ], 'Bootstrap#Password9');
            $this->fail('Owner bootstrap succeeded without its mandatory audit.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->getCode());
        }
        $this->assertDatabaseMissing('users', ['email' => 'auth010-bootstrap@example.test']);
        $this->assertSame([], $disk->files('authentication-audit-pending'));
    }

    public function test_auth010_password_recovery_rolls_back_on_mandatory_audit_failure(): void
    {
        $disk = Storage::fake('local');
        $owner = app(PlatformOwnerBootstrapService::class)->bootstrap([
            'email' => 'auth010-recovery@example.test', 'username' => 'auth010-recovery',
            'first_name' => 'Platform', 'last_name' => 'Owner',
        ], 'Bootstrap#Password9');
        DB::statement("ALTER TABLE public.audit_logs ADD CONSTRAINT auth010_reject_password_recovery CHECK (action <> 'platform_owner_password_recovered') NOT VALID");

        try {
            app(PlatformOwnerPasswordRecovery::class)->recover($owner->email, 'Recovery#Password9');
            $this->fail('Password recovery succeeded without its mandatory audit.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->getCode());
        }
        $this->assertSame($owner->password_hash, $owner->fresh()->password_hash);
        $this->assertSame($owner->auth_generation, $owner->fresh()->auth_generation);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'platform_owner_password_recovered', 'user_id' => $owner->id]);
        $this->assertSame([], $disk->files('authentication-audit-pending'));
    }

    public function test_service_refuses_second_platform_owner(): void
    {
        $service = app(
            PlatformOwnerBootstrapService::class
        );

        $service->bootstrap(
            [
                'email' => 'first-owner@example.test',
                'username' => 'platform.first',
                'first_name' => 'First',
                'last_name' => 'Owner',
            ],
            'FirstOwner#Password9'
        );

        $this->expectException(
            RuntimeException::class
        );

        $service->bootstrap(
            [
                'email' => 'second-owner@example.test',
                'username' => 'platform.second',
                'first_name' => 'Second',
                'last_name' => 'Owner',
            ],
            'SecondOwner#Password9'
        );
    }

    public function test_service_rejects_weak_temporary_password(): void
    {
        $this->expectException(
            ValidationException::class
        );

        app(
            PlatformOwnerBootstrapService::class
        )->bootstrap(
            [
                'email' => 'owner@example.test',
                'username' => 'platform.owner',
                'first_name' => 'Platform',
                'last_name' => 'Owner',
            ],
            'weakpassword'
        );
    }

    public function test_service_rejects_password_containing_username(): void
    {
        $this->expectException(
            ValidationException::class
        );

        app(
            PlatformOwnerBootstrapService::class
        )->bootstrap(
            [
                'email' => 'owner@example.test',
                'username' => 'platform.owner',
                'first_name' => 'Platform',
                'last_name' => 'Owner',
            ],
            'Platform.Owner#Secure99'
        );
    }

    public function test_command_creates_owner_without_accepting_password_as_cli_option(): void
    {
        $this->artisan(
            'shuleos:bootstrap-platform-owner',
            [
                '--email' => 'console-owner@example.test',
                '--username' => 'platform.console',
                '--first-name' => 'Console',
                '--last-name' => 'Owner',
                '--yes' => true,
            ]
        )
            ->expectsQuestion(
                'Temporary password (minimum 16 characters, upper/lowercase, number and symbol)',
                'ConsoleBootstrap#94'
            )
            ->expectsQuestion(
                'Confirm temporary password',
                'ConsoleBootstrap#94'
            )
            ->assertSuccessful();

        $user = DB::table('users')
            ->where(
                'email',
                'console-owner@example.test'
            )
            ->first();

        $this->assertNotNull(
            $user
        );

        $this->assertNull(
            $user->school_id
        );

        $this->assertSame(
            $this->platformRoleId,
            (string) $user->role_id
        );

        $this->assertNotSame(
            'ConsoleBootstrap#94',
            $user->password_hash
        );
    }

    public function test_command_redacts_unexpected_internal_exception_message(): void
    {
        $sensitiveMessage = 'SQLSTATE[08006] password=super-secret database=platform';

        $this->mock(
            PlatformOwnerBootstrapService::class,
            function ($mock) use ($sensitiveMessage) {
                $mock
                    ->shouldReceive('bootstrap')
                    ->once()
                    ->andThrow(
                        new RuntimeException(
                            $sensitiveMessage
                        )
                    );
            }
        );

        $this->artisan(
            'shuleos:bootstrap-platform-owner',
            [
                '--email' => 'redaction@example.test',
                '--username' => 'platform.redaction',
                '--first-name' => 'Redaction',
                '--last-name' => 'Test',
                '--yes' => true,
            ]
        )
            ->expectsQuestion(
                'Temporary password (minimum 16 characters, upper/lowercase, number and symbol)',
                'Redaction#Password94'
            )
            ->expectsQuestion(
                'Confirm temporary password',
                'Redaction#Password94'
            )
            ->expectsOutput(
                'Platform Owner bootstrap failed.'
            )
            ->doesntExpectOutput(
                $sensitiveMessage
            )
            ->assertFailed();
    }

    public function test_command_has_no_password_option(): void
    {
        $command = app(
            BootstrapPlatformOwner::class
        );

        $definition = $command
            ->getDefinition();

        $this->assertFalse(
            $definition->hasOption(
                'password'
            )
        );

        $this->assertFalse(
            $definition->hasOption(
                'temporary-password'
            )
        );
    }
}

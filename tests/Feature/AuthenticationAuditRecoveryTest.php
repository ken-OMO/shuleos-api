<?php

namespace Tests\Feature;

use App\Services\Auth\AuthenticationAuditRecovery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\SchoolBusinessTestDatabase;
use Tests\TestCase;

class AuthenticationAuditRecoveryTest extends TestCase
{
    public function test_auth010_retained_event_replays_once_across_fresh_php_processes(): void
    {
        SchoolBusinessTestDatabase::assertIsolated(committedFixtures: true);
        $disk = Storage::fake('local');
        $probe = <<<'PHP'
            <?php
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
            $kernel->bootstrap();
            Tests\Support\SchoolBusinessTestDatabase::assertIsolated(committedFixtures: true);
            config(['filesystems.disks.local.root' => getenv('AUTH010_TEST_SPOOL')]);
            $db = Illuminate\Support\Facades\DB::connection();
            $backend = (int) $db->selectOne('SELECT pg_backend_pid() AS pid')->pid;
            if (getenv('AUTH010_TEST_MODE') === 'write') {
                $db->beginTransaction();
                try {
                    $db->statement("ALTER TABLE public.audit_logs ADD CONSTRAINT auth010_fresh_process_rejection CHECK (action <> 'authentication_login_failed') NOT VALID");
                    $app->make(App\Services\Auth\AuthenticationAuditService::class)->record(
                        Illuminate\Http\Request::create('/auth/login', 'POST'),
                        'authentication_login_failed',
                    );
                } finally {
                    $db->rollBack();
                }
                $output = '';
            } else {
                $status = $kernel->call('auth:audit-replay', ['--limit' => 1]);
                if ($status !== 0) {
                    exit($status);
                }
                $output = trim($kernel->output());
            }
            echo json_encode(['php_pid' => getmypid(), 'backend_pid' => $backend, 'output' => $output], JSON_THROW_ON_ERROR);
            PHP;
        $run = fn (string $mode) => json_decode((new Process([PHP_BINARY], base_path(), [
            'APP_ENV' => 'testing', 'DB_URL' => '', 'LOG_CHANNEL' => 'null',
            'AUTH010_TEST_SPOOL' => $disk->path(''), 'AUTH010_TEST_MODE' => $mode,
        ], $probe, 20))->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $writer = $run('write');
        $paths = $disk->files('authentication-audit-pending');
        $this->assertCount(1, $paths);
        [$path] = $paths;
        $original = $disk->get($path);
        $event = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue(Str::isUuid($event['id']));
        $this->assertSame($event['id'].'.json', basename($path));
        $this->assertSame('authentication_login_failed', $event['action']);

        try {
            $this->assertDatabaseMissing('audit_logs', ['id' => $event['id']]);
            $first = $run('replay');
            $this->assertSame('Authentication audit replay: 1 acknowledged, 0 failed.', $first['output']);
            $disk->assertMissing($path);
            $this->assertDatabaseHas('audit_logs', [...$event, 'module' => 'Authentication']);

            $disk->put($path, $original);
            $retry = $run('replay');
            $this->assertSame('Authentication audit replay: 1 acknowledged, 0 failed.', $retry['output']);
            $disk->assertMissing($path);
            $this->assertSame(1, DB::table('audit_logs')->where('id', $event['id'])->count());
            $this->assertCount(3, array_unique(array_column([$writer, $first, $retry], 'php_pid')));
            $this->assertCount(3, array_unique(array_column([$writer, $first, $retry], 'backend_pid')));
        } finally {
            DB::table('audit_logs')->where('id', $event['id'])->delete();
        }
    }

    public function test_auth010_replay_acknowledges_the_same_event_id_only_once(): void
    {
        SchoolBusinessTestDatabase::assertIsolated(committedFixtures: true);
        $disk = Storage::fake('local');
        $event = $this->event();
        $path = 'authentication-audit-pending/'.$event['id'].'.json';
        app(AuthenticationAuditRecovery::class)->retain($event);
        $original = $disk->get($path);

        try {
            $this->artisan('auth:audit-replay')->expectsOutput('Authentication audit replay: 1 acknowledged, 0 failed.')->assertSuccessful();
            $disk->assertMissing($path);
            $this->assertDatabaseHas('audit_logs', [
                ...$event, 'module' => 'Authentication', 'old_values' => null, 'new_values' => null,
                'ip_address' => null, 'user_agent' => null,
            ]);

            // Simulate a crash after the database commits and before the file is acknowledged.
            $disk->put($path, $original);
            $this->artisan('auth:audit-replay')->expectsOutput('Authentication audit replay: 1 acknowledged, 0 failed.')->assertSuccessful();
            $disk->assertMissing($path);
            $this->assertSame(1, DB::table('audit_logs')->where('id', $event['id'])->count());
        } finally {
            DB::table('audit_logs')->where('id', $event['id'])->delete();
        }
    }

    public function test_auth010_replay_keeps_unavailable_or_invalid_entries_without_disclosing_them(): void
    {
        SchoolBusinessTestDatabase::assertIsolated(committedFixtures: true);
        $disk = Storage::fake('local');
        $event = [...$this->event(), 'school_id' => (string) Str::uuid()];
        $path = 'authentication-audit-pending/'.$event['id'].'.json';
        $invalid = 'authentication-audit-pending/'.Str::uuid().'.json';
        app(AuthenticationAuditRecovery::class)->retain($event);
        $disk->put($invalid, json_encode([...$this->event(), 'password' => 'synthetic-private'], JSON_THROW_ON_ERROR));

        try {
            $this->artisan('auth:audit-replay')->expectsOutput('Authentication audit replay: 0 acknowledged, 2 failed.')->assertExitCode(1);
            $disk->assertExists([$path, $invalid]);
            $this->assertDatabaseMissing('audit_logs', ['id' => $event['id']]);
        } finally {
            DB::table('audit_logs')->where('id', $event['id'])->delete();
        }
    }

    private function event(): array
    {
        return [
            'id' => (string) Str::uuid(), 'school_id' => null, 'user_id' => null,
            'action' => 'authentication_login_failed', 'created_at' => now()->toDateTimeString(),
        ];
    }
}

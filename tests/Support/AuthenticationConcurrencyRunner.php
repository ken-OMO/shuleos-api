<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

final class AuthenticationConcurrencyRunner
{
    public function run(
        string $userId,
        array $requests,
        ?\Closure $beforeRelease = null,
        bool $ordered = false
    ): array {
        $this->assertSafeEnvironment();

        if ($ordered && $beforeRelease !== null) {
            throw new RuntimeException('Ordered mode does not accept a parent mutation.');
        }

        if (count($requests) !== 2) {
            throw new RuntimeException('Exactly two workers are required.');
        }

        $workers = [];
        $inputs = [];
        $pids = [];
        $results = [];
        $lockHeld = false;

        $parentPid = (int) DB::selectOne(
            'select pg_backend_pid() as pid'
        )->pid;

        try {
            foreach ($requests as $index => $request) {
                $input = new InputStream;

                $process = new Process(
                    [
                        PHP_BINARY,
                        base_path('tests/Support/authentication_concurrency_worker.php'),
                    ],
                    base_path(),
                    [
                        'APP_ENV' => 'testing',
                        'APP_DEBUG' => 'false',
                        'DB_CONNECTION' => 'pgsql',
                        'DB_DATABASE' => 'shuleos_assessment_fk_test',
                        'DB_URL' => '',
                        'DATABASE_URL' => '',
                        'CACHE_STORE' => 'array',
                        'SESSION_DRIVER' => 'array',
                        'QUEUE_CONNECTION' => 'sync',
                        'MAIL_MAILER' => 'array',
                        'BCRYPT_ROUNDS' => '4',
                        'BOARDING_REPORTING_SCHEDULER_ENABLED' => 'false',
                        'TRANSPORT_REPORTING_SCHEDULER_ENABLED' => 'false',
                        'TRANSPORT_REPORTING_SCHEDULER_ACTORS' => '{}',
                        'STUDENT_ELECTION_STATIONS_ENABLED' => 'false',
                        'TELESCOPE_ENABLED' => 'false',
                    ]
                );

                $process->setTimeout(40);
                $process->setInput($input);

                $workers[$index] = $process;
                $inputs[$index] = $input;

                $input->write(
                    json_encode($ordered ? array_merge($request, ['hold_commit' => $index === 0]) : $request, JSON_THROW_ON_ERROR).PHP_EOL
                );

                $process->start();
            }

            foreach ($workers as $index => $process) {
                $ready = $this->awaitEvent($process, 'ready', 10);

                $pids[$index] = (int) ($ready['pid'] ?? 0);
            }

            if (
                in_array(0, $pids, true)
                || in_array($parentPid, $pids, true)
                || count(array_unique($pids)) !== count($pids)
            ) {
                throw new RuntimeException(
                    'Workers do not have independent PostgreSQL connections.'
                );
            }

            if ($ordered) {
                $inputs[0]->write('start'.PHP_EOL);
                $applied = $this->awaitEvent($workers[0], 'applied', 10);
                if ((int) $applied['pid'] !== $pids[0]) {
                    throw new RuntimeException('First worker identity changed.');
                }
                $inputs[1]->write('start'.PHP_EOL);
                $inputs[1]->close();
                $this->awaitContention([$workers[1]], [$pids[1]], $pids[0]);
                $blockingPids = DB::selectOne(
                    'select to_json(pg_blocking_pids(cast(? as integer)))::text as pids',
                    [$pids[1]]
                )->pids;
                $inputs[0]->write('commit'.PHP_EOL);
                $inputs[0]->close();

                foreach ($workers as $index => $process) {
                    $result = $this->awaitEvent($process, 'result', 20);
                    if ($process->wait() !== 0 || (int) $result['pid'] !== $pids[$index]) {
                        throw new RuntimeException('Ordered worker failed.');
                    }
                    $results[$index] = $result;
                }

                return [
                    'parent_pid' => $parentPid,
                    'worker_pids' => array_values($pids),
                    'contention_verified' => true,
                    'blocking_pids' => json_decode($blockingPids, true, flags: JSON_THROW_ON_ERROR),
                    'first_applied' => $applied,
                    'responses' => array_values($results),
                ];
            }

            DB::beginTransaction();
            $lockHeld = true;

            $target = DB::table('users')
                ->where('id', $userId)
                ->where('is_deleted', false)
                ->lockForUpdate()
                ->first();

            if (! $target) {
                throw new RuntimeException('Concurrency target not found.');
            }

            foreach ($inputs as $input) {
                $input->write('start'.PHP_EOL);
                $input->close();
            }

            $this->awaitContention(
                $workers,
                $pids,
                $parentPid
            );

            /*
             * Optional deterministic account-state mutation.
             *
             * Both workers have reached verified PostgreSQL lock
             * contention before this callback executes.
             *
             * The callback runs inside the parent's transaction
             * while the target user row remains locked.
             */
            if ($beforeRelease !== null) {
                $beforeRelease($parentPid, array_values($pids));

                if (DB::transactionLevel() !== 1) {
                    throw new RuntimeException(
                        'Concurrency callback changed the transaction boundary.'
                    );
                }
            }

            DB::commit();
            $lockHeld = false;

            foreach ($workers as $index => $process) {
                $result = $this->awaitEvent(
                    $process,
                    'result',
                    20
                );

                $exitCode = $process->wait();

                if (
                    $exitCode !== 0
                    || (int) ($result['pid'] ?? 0) !== $pids[$index]
                ) {
                    throw new RuntimeException(
                        'Authentication worker did not complete correctly.'
                    );
                }

                $results[$index] = $result;
            }

            return [
                'parent_pid' => $parentPid,
                'worker_pids' => array_values($pids),
                'contention_verified' => true,
                'responses' => array_values($results),
            ];
        } finally {
            if ($lockHeld && DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            foreach ($workers as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
        }
    }

    private function assertSafeEnvironment(): void
    {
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
                'Unsafe authentication concurrency environment.'
            );
        }
    }

    private function awaitEvent(
        Process $process,
        string $expected,
        int $seconds
    ): array {
        $deadline = microtime(true) + $seconds;

        do {
            $running = $process->isRunning();

            foreach (explode("\n", $process->getOutput()) as $line) {
                $event = json_decode(trim($line), true);

                if (! is_array($event)) {
                    continue;
                }

                if (($event['event'] ?? null) === 'error') {
                    throw new RuntimeException(
                        'Authentication worker error: '
                        .($event['type'] ?? 'unknown')
                    );
                }

                if (($event['event'] ?? null) === $expected) {
                    return $event;
                }
            }

            if (! $running) {
                throw new RuntimeException(
                    'Worker exited before expected event: '.$expected
                );
            }

            $process->checkTimeout();

            usleep(20000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException(
            'Timed out waiting for worker event: '.$expected
        );
    }

    private function awaitContention(
        array $workers,
        array $pids,
        int $parentPid
    ): void {
        $deadline = microtime(true) + 7;

        do {
            foreach ($workers as $process) {
                if (! $process->isRunning()) {
                    throw new RuntimeException(
                        'Worker exited before contention was verified.'
                    );
                }

                $process->checkTimeout();
            }

            $allBlocked = true;

            foreach ($pids as $pid) {
                $result = DB::selectOne(
                    <<<'SQL'
                    WITH RECURSIVE blockers(pid) AS (
                        SELECT unnest(pg_blocking_pids(CAST(? AS integer)))
                        UNION
                        SELECT unnest(pg_blocking_pids(blockers.pid))
                        FROM blockers
                    )
                    SELECT CASE WHEN EXISTS (
                        SELECT 1 FROM blockers WHERE pid = CAST(? AS integer)
                    ) THEN 1 ELSE 0 END AS blocked
                    SQL,
                    [$pid, $parentPid]
                );

                if ((int) $result->blocked !== 1) {
                    $allBlocked = false;
                    break;
                }
            }

            if ($allBlocked) {
                return;
            }

            usleep(20000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException(
            'Both workers did not demonstrate PostgreSQL row-lock contention.'
        );
    }
}

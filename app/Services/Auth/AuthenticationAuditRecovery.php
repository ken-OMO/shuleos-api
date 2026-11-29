<?php

declare(strict_types=1);

namespace App\Services\Auth;

use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class AuthenticationAuditRecovery
{
    private const DIRECTORY = 'authentication-audit-pending';

    private const ACTIONS = [
        'authentication_login_failed',
        'authentication_login_access_unavailable',
        'authentication_temporary_password_expired',
        'authentication_first_login_activation_delivery_failed',
        'authentication_first_login_activation_required',
        'authentication_login_succeeded',
        'authentication_first_login_activated',
        'platform_authentication_password_failed',
        'platform_authentication_temporary_password_expired',
        'platform_authentication_otp_delivery_failed',
        'platform_authentication_otp_delivery_rejected',
        'platform_authentication_otp_challenge_created',
        'platform_authentication_otp_failed',
        'platform_authentication_otp_verified_activation_required',
        'platform_authentication_login_succeeded',
        'platform_owner_first_login_activated',
    ];

    /** @param array{id: string, school_id: ?string, user_id: ?string, action: string, created_at: string} $event */
    public static function row(array $event, ?string $ip = null): array
    {
        return [...$event,
            'module' => 'Authentication', 'table_name' => 'users', 'record_id' => $event['user_id'],
            'description' => Str::headline($event['action']), 'old_values' => null, 'new_values' => null,
            'ip_address' => $ip, 'user_agent' => null,
        ];
    }

    public function retain(array $event): void
    {
        $event = $this->validated($event);
        $directory = Storage::disk('local')->path(self::DIRECTORY);
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create the private audit recovery directory.');
        }

        $temporary = tempnam($directory, 'pending-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create an audit recovery file.');
        }

        try {
            $content = json_encode($event, JSON_THROW_ON_ERROR);
            if (dirname($temporary) !== realpath($directory)
                || file_put_contents($temporary, $content, LOCK_EX) !== strlen($content)
                || ! rename($temporary, $directory.DIRECTORY_SEPARATOR.$event['id'].'.json')) {
                throw new RuntimeException('Cannot persist the audit recovery event.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** @return array{replayed: int, failed: int} */
    public function replay(int $limit): array
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql' || $connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()
            || $limit < 1 || $limit > 1000) {
            throw new RuntimeException('Audit replay requires PostgreSQL, no outer transaction, and a limit of 1 to 1000.');
        }

        $directory = Storage::disk('local')->path(self::DIRECTORY);
        $result = ['replayed' => 0, 'failed' => 0];
        if (! is_dir($directory)) {
            return $result;
        }

        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($limit-- === 0) {
                break;
            }
            if ($entry->getExtension() !== 'json') {
                continue;
            }

            try {
                if (! $entry->isFile() || $entry->isLink() || $entry->getSize() > 2048) {
                    throw new RuntimeException('Invalid audit recovery file.');
                }
                $path = $entry->getPathname();
                $content = file_get_contents($path, length: 2049);
                $event = $this->validated(json_decode($content === false ? '' : $content, true, flags: JSON_THROW_ON_ERROR));
                if ($entry->getBasename('.json') !== $event['id']) {
                    throw new RuntimeException('Audit recovery identity mismatch.');
                }
                // Autocommit makes the row durable before the file is removed.
                // PostgreSQL's primary key makes retry and concurrent replay idempotent.
                $inserted = $connection->table('audit_logs')->insertOrIgnore(self::row($event));
                if ($inserted === 0 && ! $connection->table('audit_logs')->useWritePdo()
                    ->where($event)->where('module', 'Authentication')->exists()) {
                    throw new RuntimeException('Audit recovery row was not persisted.');
                }
                if (! @unlink($path) && is_file($path)) {
                    throw new RuntimeException('Cannot acknowledge the audit recovery event.');
                }
                $result['replayed']++;
            } catch (Throwable) {
                $result['failed']++;
            }
        }

        return $result;
    }

    /** @return array{id: string, school_id: ?string, user_id: ?string, action: string, created_at: string} */
    private function validated(mixed $event): array
    {
        if (! is_array($event) || count($event) !== 5
            || ! isset($event['id'], $event['action'], $event['created_at'])
            || ! array_key_exists('school_id', $event) || ! array_key_exists('user_id', $event)
            || ! is_string($event['id']) || ! Str::isUuid($event['id'])
            || ! in_array($event['action'], self::ACTIONS, true)
            || ! is_string($event['created_at'])
            || preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $event['created_at']) !== 1) {
            throw new RuntimeException('Invalid audit recovery event.');
        }

        foreach (['school_id', 'user_id'] as $key) {
            if ($event[$key] !== null && (! is_string($event[$key]) || ! Str::isUuid($event[$key]))) {
                throw new RuntimeException('Invalid audit recovery identity.');
            }
        }

        return $event;
    }
}

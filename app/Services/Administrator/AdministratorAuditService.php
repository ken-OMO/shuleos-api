<?php

namespace App\Services\Administrator;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdministratorAuditService
{
    public function record(User $actor, string $action, string $table, ?string $recordId, array $old = [], array $new = [], ?string $targetSchoolId = null): void
    {
        $blocked = ['password', 'password_hash', 'password_reset_token', 'token', 'secret', 'storage_id', 'push_token', 'push_token_encrypted', 'payload', 'exception'];
        $sanitize = fn (array $data) => collect($data)->except($blocked)->map(fn ($value) => is_string($value) ? Str::limit(strip_tags($value), 1000, '') : $value)->all();
        $values = [
            'id' => (string) Str::uuid(), 'school_id' => $targetSchoolId ?: $actor->school_id, 'user_id' => $actor->id,
            'module' => 'Administrator Portal', 'action' => $action, 'table_name' => $table, 'record_id' => $recordId,
            'description' => Str::headline($action), 'old_values' => $old ? json_encode($sanitize($old)) : null,
            'new_values' => $new ? json_encode($sanitize($new)) : null, 'ip_address' => null, 'user_agent' => null, 'created_at' => now(),
        ];

        if ($action !== 'administrator_user_unlock') {
            $audit = DB::table('audit_logs');
            $written = DB::connection()->getDriverName() === 'pgsql'
                ? $audit->insertOrIgnore($values) === 1
                : $audit->insert($values);
            if (! $written) {
                throw new \RuntimeException('Administrator audit insertion failed.');
            }

            return;
        }

        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $level = $connection->transactionLevel();

        $assertConnection = static function () use ($connection, $pdo, $level, $actor): void {
            if (
                $connection->getDriverName() !== 'pgsql'
                || DB::connection() !== $connection
                || $actor->getConnection() !== $connection
                || $connection->getPdo() !== $pdo
                || ! $pdo->inTransaction()
                || $level < 1
                || $connection->transactionLevel() !== $level
            ) {
                throw new \RuntimeException('Unlock audit transaction mismatch.');
            }
        };

        $assertConnection();

        $values['old_values'] = json_encode($sanitize($old), JSON_THROW_ON_ERROR);
        $values['new_values'] = json_encode($sanitize($new), JSON_THROW_ON_ERROR);

        if ($connection->table('audit_logs')->insert($values) !== true) {
            throw new \RuntimeException('Unlock audit insertion failed.');
        }

        $assertConnection();

        $persisted = $connection->table('audit_logs')
            ->useWritePdo()
            ->where('id', $values['id'])
            ->first();

        if ($persisted === null) {
            throw new \RuntimeException('Unlock audit persistence verification failed.');
        }

        foreach (['id', 'school_id', 'user_id', 'module', 'action', 'table_name', 'record_id'] as $field) {
            if ($persisted->{$field} !== $values[$field]) {
                throw new \RuntimeException('Unlock audit persistence verification failed.');
            }
        }

        foreach (['old_values', 'new_values'] as $field) {
            try {
                $expected = json_decode($values[$field], false, 512, JSON_THROW_ON_ERROR);
                $actual = json_decode($persisted->{$field} ?? '', false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new \RuntimeException('Unlock audit persistence verification failed.', 0, $exception);
            }

            if (! $expected instanceof \stdClass || ! $actual instanceof \stdClass) {
                throw new \RuntimeException('Unlock audit persistence verification failed.');
            }

            $expected = get_object_vars($expected);
            $actual = get_object_vars($actual);
            ksort($expected);
            ksort($actual);

            if ($actual !== $expected) {
                throw new \RuntimeException('Unlock audit persistence verification failed.');
            }
        }

        foreach (['description', 'ip_address', 'user_agent'] as $field) {
            if ($persisted->{$field} !== $values[$field]) {
                throw new \RuntimeException('Unlock audit persistence verification failed.');
            }
        }

        if (! is_string($persisted->created_at) || $persisted->created_at !== $values['created_at']->format($connection->getQueryGrammar()->getDateFormat())) {
            throw new \RuntimeException('Unlock audit persistence verification failed.');
        }

        $assertConnection();
    }
}

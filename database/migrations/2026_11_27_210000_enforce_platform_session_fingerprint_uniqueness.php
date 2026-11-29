<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1) {
            throw new RuntimeException('Transactional PostgreSQL migration required.');
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement("SET LOCAL statement_timeout = '60s'");
        DB::statement('LOCK TABLE authentication_sessions IN SHARE MODE');

        if (DB::selectOne('SELECT 1 FROM authentication_sessions WHERE school_id IS NULL AND token_jti_hash IS NOT NULL GROUP BY token_jti_hash HAVING COUNT(*) > 1 LIMIT 1') !== null) {
            throw new RuntimeException('Duplicate platform session fingerprints prevent migration.');
        }

        DB::statement('CREATE UNIQUE INDEX auth_sessions_platform_jti_unique ON authentication_sessions (token_jti_hash) WHERE school_id IS NULL AND token_jti_hash IS NOT NULL');
    }

    public function down(): void
    {
        throw new RuntimeException('Platform session fingerprint integrity cannot be safely rolled back.');
    }
};

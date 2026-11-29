<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE public.jwt_revocations (
                security_domain varchar(96) NOT NULL,
                token_digest varchar(64) NOT NULL,
                effective_at bigint NOT NULL,
                retain_until bigint NOT NULL,
                CONSTRAINT jwt_revocations_pkey PRIMARY KEY (security_domain, token_digest),
                CONSTRAINT jwt_revocations_digest_check CHECK (token_digest ~ '^[0-9a-f]{64}$'),
                CONSTRAINT jwt_revocations_time_check CHECK (effective_at > 0 AND retain_until >= effective_at)
            )
            SQL);

        DB::statement('CREATE INDEX jwt_revocations_retention_idx ON public.jwt_revocations (retain_until)');
    }

    public function down(): void
    {
        throw new LogicException('Rolling back this migration would discard JWT revocation history.');
    }
};

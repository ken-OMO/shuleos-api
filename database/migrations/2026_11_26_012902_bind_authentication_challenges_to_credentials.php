<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('authentication_challenges', function (Blueprint $table): void {
            $table->unsignedBigInteger('auth_generation')->nullable();
            $table->string('credential_fingerprint', 64)->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Authentication credential binding cannot be removed by an automatic rollback.'
        );
    }
};

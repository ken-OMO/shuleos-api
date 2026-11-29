<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class AuthenticationAuditService
{
    public function record(Request $request, string $action, ?User $user = null): void
    {
        $event = null;
        $reason = 'write_failed';
        try {
            $event = [
                'id' => (string) Str::uuid(), 'school_id' => $user?->school_id, 'user_id' => $user?->id,
                'action' => $action, 'created_at' => now()->toDateTimeString(),
            ];
            // PostgreSQL needs a savepoint to contain an optional audit write
            // failure when its caller is already inside a transaction.
            $written = DB::transaction(function () use ($request, $event, &$reason): bool {
                if (! Schema::hasTable('audit_logs')) {
                    $reason = 'storage_missing';

                    return false;
                }

                return DB::table('audit_logs')->insertOrIgnore(AuthenticationAuditRecovery::row($event, $request->ip())) === 1;
            });
            if ($written) {
                return;
            }
        } catch (Throwable) {
            // Never propagate an optional audit failure into authentication.
        }

        $retained = false;
        try {
            if ($event !== null) {
                app(AuthenticationAuditRecovery::class)->retain($event);
                $retained = true;
            }
        } catch (Throwable) {
            // Recovery storage is also optional for the authentication decision.
        }

        try {
            Log::warning('authentication_audit_write_unavailable', [
                'reason' => $reason, 'retained_for_replay' => $retained,
            ]);
        } catch (Throwable) {
            // An unavailable logging sink cannot change authentication either.
        }
    }
}

<?php

namespace App\Services\Auth;

use App\Models\AuthenticationSession;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PlatformSessionService
{
    public function fingerprint(string $jti): string
    {
        if (trim($jti) === '') {
            throw new AuthenticationException('Unauthenticated.');
        }

        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            throw new RuntimeException(
                'Application security key is unavailable.'
            );
        }

        return hash_hmac('sha256', $jti, $key);
    }

    /**
     * The caller must verify the JWT and its identity claims first.
     */
    public function requireActive(
        User $user,
        string $jti,
        bool $lock = false
    ): AuthenticationSession {
        if ($user->school_id !== null) {
            throw new AuthenticationException('Unauthenticated.');
        }

        if ($lock && DB::transactionLevel() < 1) {
            throw new RuntimeException(
                'Session locking requires an active transaction.'
            );
        }

        $query = AuthenticationSession::query()
            ->where('user_id', $user->getKey())
            ->whereNull('school_id')
            ->where('token_jti_hash', $this->fingerprint($jti))
            ->orderBy('id')
            ->limit(2);

        if ($lock) {
            $query->lockForUpdate();
        }

        $sessions = $query->get();

        if ($sessions->count() !== 1) {
            throw new AuthenticationException('Unauthenticated.');
        }

        $session = $sessions->first();

        if (! $session || $session->isRevoked()) {
            throw new AuthenticationException('Unauthenticated.');
        }

        return $session;
    }
}

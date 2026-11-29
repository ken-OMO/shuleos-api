<?php

namespace App\Services\Auth;

use App\Models\AuthenticationChallenge;
use App\Models\User;
use Closure;

final class AuthenticationChallengeLocks
{
    /**
     * Call inside the transaction that will verify or consume the challenge.
     * The initial read only locates the rows; it does not authorize the request.
     *
     * @param  (Closure(AuthenticationChallenge): void)|null  $lockSchool
     * @return array{User|null, AuthenticationChallenge|null}
     */
    public static function acquire(string $challengeId, bool $platform, ?Closure $lockSchool = null): array
    {
        $candidate = AuthenticationChallenge::query()->whereKey($challengeId)
            ->when($platform, fn ($query) => $query->whereNull('school_id'),
                fn ($query) => $query->whereNotNull('school_id'))
            ->first(['id', 'user_id', 'school_id']);

        if (! $candidate) {
            return [null, null];
        }

        if ($lockSchool !== null) {
            $lockSchool($candidate);
        }

        $user = User::query()->whereKey($candidate->user_id)
            ->where('school_id', $candidate->school_id)
            ->when($platform, fn ($query) => $query->with('role'))
            ->lockForUpdate()->first();

        if (! $user) {
            return [null, null];
        }

        $challenge = AuthenticationChallenge::query()->whereKey($challengeId)
            ->where('user_id', $user->getKey())
            ->where('school_id', $user->school_id)
            ->lockForUpdate()->first();

        return [$user, $challenge];
    }
}

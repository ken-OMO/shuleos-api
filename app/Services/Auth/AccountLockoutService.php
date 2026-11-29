<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

class AccountLockoutService
{
    public function canAttempt(?User $user): bool
    {
        return $user !== null
            && $user->active
            && ! $user->is_deleted
            && ! $user->suspended_at
            && ! $user->account_locked_until?->isFuture();
    }

    public function recordFailure(User $snapshot): bool
    {
        return DB::transaction(function () use ($snapshot): bool {
            $current = User::query()
                ->whereKey($snapshot->getKey())
                ->lockForUpdate()
                ->first();

            if (
                ! $this->canAttempt($current)
                || ! $this->matchesCredentialSnapshot($current, $snapshot)
            ) {
                return false;
            }

            $maximum = $this->maximumAttempts();
            $duration = $this->durationMinutes();
            $now = now();

            $previousAttempts = $current->account_locked_until !== null
                && $current->account_locked_until->lessThanOrEqualTo($now)
                    ? 0
                    : max(0, (int) $current->failed_login_attempts);

            $attempts = min(
                $maximum,
                $previousAttempts + 1
            );

            $this->persistLockoutState($current, [
                'failed_login_attempts' => $attempts,
                'last_failed_login' => $now,
                'account_locked_until' => $attempts >= $maximum
                    ? $now->copy()->addMinutes($duration)
                    : null,
            ]);

            return true;
        }, 3);
    }

    public function recordSuccessfulLogin(User $snapshot): ?User
    {
        return DB::transaction(function () use ($snapshot): ?User {
            $current = User::query()
                ->whereKey($snapshot->getKey())
                ->lockForUpdate()
                ->first();

            if (
                ! $current
                || ! $this->canAttempt($current)
                || ! $this->matchesCredentialSnapshot($current, $snapshot)
            ) {
                return null;
            }

            if (
                $current->first_login !== $snapshot->first_login
                || $current->temporary_password !== $snapshot->temporary_password
                || (string) $current->temporary_password_expires_at
                    !== (string) $snapshot->temporary_password_expires_at
                || (string) $current->force_password_reset_at
                    !== (string) $snapshot->force_password_reset_at
            ) {
                return null;
            }

            if (
                $current->temporary_password
                && (
                    ! $current->temporary_password_expires_at
                    || $current->temporary_password_expires_at->isPast()
                )
            ) {
                return null;
            }

            $this->persistLockoutState($current, [
                'failed_login_attempts' => 0,
                'account_locked_until' => null,
                'last_login' => now(),
            ]);

            return $current;
        }, 3);
    }

    public function matchesCredentialSnapshot(
        User $current,
        User $snapshot
    ): bool {
        return (string) $current->getKey() === (string) $snapshot->getKey()
            && $current->school_id === $snapshot->school_id
            && $current->role_id === $snapshot->role_id
            && (int) $current->auth_generation === (int) $snapshot->auth_generation
            && hash_equals(
                (string) $current->password_hash,
                (string) $snapshot->password_hash
            );
    }

    private function persistLockoutState(User $user, array $state): void
    {
        $user->forceFill($state);
        $expected = [];
        foreach (array_keys($state) as $attribute) {
            $expected[$attribute] = $user->getAttribute($attribute);
        }

        if (! $user->save()) {
            throw new RuntimeException('Account lockout state could not be saved.');
        }

        $persisted = $user->newModelQuery()->useWritePdo()->whereKey($user->getKey())->first();

        if ($persisted === null) {
            throw new RuntimeException('Account lockout state could not be verified.');
        }

        foreach ($expected as $attribute => $value) {
            $actual = $persisted->getAttribute($attribute);
            $matches = $value instanceof DateTimeInterface
                ? $actual instanceof DateTimeInterface && $value->format('U.u') === $actual->format('U.u')
                : $value === $actual;

            if (! $matches) {
                throw new RuntimeException('Account lockout state could not be verified.');
            }
        }
    }

    private function maximumAttempts(): int
    {
        $value = config('authentication_security.password_lockout.max_attempts');

        if (! is_int($value) || $value < 1) {
            throw new LogicException(
                'Invalid authentication lockout attempt limit.'
            );
        }

        return $value;
    }

    private function durationMinutes(): int
    {
        $value = config('authentication_security.password_lockout.duration_minutes');

        if (! is_int($value) || $value < 1) {
            throw new LogicException(
                'Invalid authentication lockout duration.'
            );
        }

        return $value;
    }
}

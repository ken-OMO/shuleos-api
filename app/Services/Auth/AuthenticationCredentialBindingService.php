<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\AuthenticationChallenge;
use App\Models\User;
use LogicException;

class AuthenticationCredentialBindingService
{
    /**
     * @return array{auth_generation: int, credential_fingerprint: string}
     */
    public function attributesFor(User $user): array
    {
        return [
            'auth_generation' => $this->generation($user),
            'credential_fingerprint' => $this->fingerprint($user),
        ];
    }

    public function fingerprint(User $user): string
    {
        if (
            ! is_string($user->getKey())
            || $user->getKey() === ''
            || ! is_string($user->password_hash)
            || $user->password_hash === ''
        ) {
            throw new LogicException(
                'Invalid authentication credential snapshot.'
            );
        }

        $payload = [
            'version' => 1,
            'user_id' => $user->getKey(),
            'school_id' => $user->school_id,
            'role_id' => $user->role_id,
            'password_hash' => $user->password_hash,
            'email' => $user->email,
            'auth_generation' => $this->generation($user),
            'invitation_generation' => $user->invitation_generation,
            'requires_school_code' => (bool) $user->requires_school_code,
            'first_login' => (bool) $user->first_login,
            'temporary_password' => (bool) $user->temporary_password,
            'temporary_password_expires_at' => $user->temporary_password_expires_at?->getTimestamp(),
            'force_password_reset_at' => $user->force_password_reset_at?->getTimestamp(),
            'active' => (bool) $user->active,
            'is_deleted' => (bool) $user->is_deleted,
            'suspended_at' => $user->suspended_at?->getTimestamp(),
            'mfa_enabled' => (bool) $user->mfa_enabled,
        ];

        return hash_hmac(
            'sha256',
            json_encode($payload, JSON_THROW_ON_ERROR),
            $this->signingKey()
        );
    }

    public function matches(
        AuthenticationChallenge $challenge,
        User $user
    ): bool {
        if (
            ! is_string($user->getKey())
            || $user->getKey() === ''
            || $challenge->user_id !== $user->getKey()
            || $challenge->school_id !== $user->school_id
            || ! is_int($challenge->auth_generation)
            || $challenge->auth_generation < 1
            || $challenge->auth_generation !== $user->auth_generation
            || ! is_string($challenge->credential_fingerprint)
            || preg_match(
                '/\A[0-9a-f]{64}\z/',
                $challenge->credential_fingerprint
            ) !== 1
        ) {
            return false;
        }

        return hash_equals(
            $challenge->credential_fingerprint,
            $this->fingerprint($user)
        );
    }

    public function matchesSnapshot(
        User $current,
        User $snapshot
    ): bool {
        return hash_equals(
            $this->fingerprint($snapshot),
            $this->fingerprint($current)
        );
    }

    private function generation(User $user): int
    {
        $generation = $user->auth_generation;

        if (! is_int($generation) || $generation < 1) {
            throw new LogicException(
                'Invalid authentication generation.'
            );
        }

        return $generation;
    }

    private function signingKey(): string
    {
        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            throw new LogicException(
                'Authentication credential binding key is unavailable.'
            );
        }

        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true);
        }

        if (! is_string($key) || strlen($key) !== 32) {
            throw new LogicException(
                'Invalid authentication credential binding key.'
            );
        }

        return hash_hmac(
            'sha256',
            'shuleos:authentication:credential-binding:v1',
            $key,
            true
        );
    }
}

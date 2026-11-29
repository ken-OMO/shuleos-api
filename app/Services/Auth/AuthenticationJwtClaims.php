<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Str;
use JsonException;

final class AuthenticationJwtClaims
{
    /**
     * Inspect the original, unverified claims of a JWT.
     *
     * Before verification, callers may use these claims only to
     * reject malformed input. They must verify the exact token
     * before account lookup, authentication or authorization.
     *
     * This method does not verify signatures or token validity.
     *
     * @return array<string, mixed>
     */
    public static function fromUnverifiedToken(string $token): array
    {
        $segments = explode('.', $token);

        if (count($segments) !== 3
            || $segments[1] === ''
            || preg_match('/\A[A-Za-z0-9_-]+\z/', $segments[1]) !== 1) {
            throw new AuthenticationException('Unauthenticated.');
        }

        $payload = strtr($segments[1], '-_', '+/');

        $payload .= str_repeat(
            '=',
            (4 - strlen($payload) % 4) % 4
        );

        $decoded = base64_decode($payload, true);

        if ($decoded === false) {
            throw new AuthenticationException('Unauthenticated.');
        }

        try {
            $claims = json_decode(
                $decoded,
                false,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new AuthenticationException('Unauthenticated.');
        }

        if (! $claims instanceof \stdClass) {
            throw new AuthenticationException('Unauthenticated.');
        }

        return (array) $claims;
    }

    /**
     * Validate original identity claims before resolving an account.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function assertValidIdentity(array $claims): void
    {
        self::assertValidStandardClaims($claims);

        $subject = $claims['sub'] ?? null;
        $generation = $claims['auth_generation'] ?? null;

        if (! is_string($subject)
            || ! Str::isUuid($subject)
            || ! array_key_exists('school_id', $claims)
            || ! is_int($generation)
            || $generation < 1) {
            throw new AuthenticationException('Unauthenticated.');
        }

        $schoolId = $claims['school_id'];

        if ($schoolId !== null
            && (! is_string($schoolId) || ! Str::isUuid($schoolId))) {
            throw new AuthenticationException('Unauthenticated.');
        }
    }

    /**
     * Require original standard claims without vendor defaults.
     *
     * @param  array<string, mixed>  $claims
     */
    private static function assertValidStandardClaims(array $claims): void
    {
        foreach (['iss', 'jti'] as $name) {
            if (! isset($claims[$name])
                || ! is_string($claims[$name])
                || trim($claims[$name]) === '') {
                throw new AuthenticationException('Unauthenticated.');
            }
        }

        foreach (['iat', 'exp', 'nbf'] as $name) {
            if (! isset($claims[$name])
                || ! is_int($claims[$name])
                || $claims[$name] < 1) {
                throw new AuthenticationException('Unauthenticated.');
            }
        }

        if (config('jwt.lock_subject', true)) {
            $provider = $claims['prv'] ?? null;

            if (! is_string($provider)
                || ! hash_equals(sha1(User::class), $provider)) {
                throw new AuthenticationException('Unauthenticated.');
            }
        }
    }

    /**
     * Match original identity claims against an authoritative account.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function assertMatchesUser(array $claims, User $user): void
    {
        self::assertValidIdentity($claims);

        if ($claims['sub'] !== (string) $user->getKey()
            || $claims['school_id'] !== $user->school_id
            || ! is_int($user->auth_generation)
            || $user->auth_generation < 1
            || $claims['auth_generation'] !== $user->auth_generation) {
            throw new AuthenticationException('Unauthenticated.');
        }
    }
}

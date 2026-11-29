<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use PHPOpenSourceSaver\JWTAuth\Blacklist;
use PHPOpenSourceSaver\JWTAuth\Contracts\Providers\Storage;
use PHPOpenSourceSaver\JWTAuth\Payload;
use PHPOpenSourceSaver\JWTAuth\Support\Utils;

final class PostgresJwtBlacklist extends Blacklist
{
    private const DOMAIN = 'shuleos-api';

    public function __construct(Storage $storage, private readonly Connection $connection)
    {
        parent::__construct($storage);
    }

    public function add(Payload $payload): bool
    {
        if (! $payload->hasKey('exp')) {
            return $this->addForever($payload);
        }

        return $this->persist($payload, $this->getGraceTimestamp(), $this->retentionDeadline($payload));
    }

    public function addForever(Payload $payload): bool
    {
        return $this->persist($payload, Utils::now()->getTimestamp(), PHP_INT_MAX);
    }

    public function has(Payload $payload): bool
    {
        $now = Utils::now()->getTimestamp();

        if ($this->entry($payload)->useWritePdo()
            ->where('effective_at', '<=', $now)
            ->where('retain_until', '>', $now)
            ->exists()) {
            return true;
        }

        // The vendor cache uses the original JTI and its own tag namespace.
        $legacy = $this->storage->get(parent::getKey($payload));
        if ($legacy === 'forever') {
            $this->addForever($payload);

            return true;
        }

        if (! is_array($legacy) || ! is_int($legacy['valid_until'] ?? null)) {
            return false;
        }

        $retainUntil = $this->retentionDeadline($payload);
        if ($retainUntil > $now && $legacy['valid_until'] < $retainUntil) {
            $this->persist($payload, $legacy['valid_until'], $retainUntil);
        }

        return $legacy['valid_until'] <= $now;
    }

    public function remove(Payload $payload): bool
    {
        $removed = $this->entry($payload)->delete() > 0;
        $removedFromCache = $this->storage->destroy(parent::getKey($payload));

        return $removed || $removedFromCache;
    }

    public function clear(): bool
    {
        // Only reset PostgreSQL history. The legacy store may share a cache
        // with unrelated application data and its flush can be store-wide.
        $this->entries()->delete();

        return true;
    }

    private function retentionDeadline(Payload $payload): int
    {
        if (! $payload->hasKey('exp')) {
            return PHP_INT_MAX;
        }

        return max($payload['exp'], $payload['iat'] + $this->getRefreshTTL() * 60) + 60;
    }

    private function persist(Payload $payload, int $effectiveAt, int $retainUntil): bool
    {
        return $this->connection->statement(<<<'SQL'
            INSERT INTO public.jwt_revocations (security_domain, token_digest, effective_at, retain_until)
            VALUES (?, ?, ?, ?)
            ON CONFLICT (security_domain, token_digest) DO UPDATE SET
                effective_at = LEAST(jwt_revocations.effective_at, EXCLUDED.effective_at),
                retain_until = GREATEST(jwt_revocations.retain_until, EXCLUDED.retain_until)
            SQL, [self::DOMAIN, $this->getKey($payload), min($effectiveAt, $retainUntil), $retainUntil]);
    }

    public function getKey(Payload $payload): string
    {
        return hash('sha256', (string) parent::getKey($payload));
    }

    private function entries(): Builder
    {
        return $this->connection->table('public.jwt_revocations')->where('security_domain', self::DOMAIN);
    }

    private function entry(Payload $payload): Builder
    {
        return $this->entries()->where('token_digest', $this->getKey($payload));
    }
}

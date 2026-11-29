<?php

namespace Tests\Feature;

use App\Services\Auth\PostgresJwtBlacklist;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Blacklist;
use PHPOpenSourceSaver\JWTAuth\Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\Support\AuthenticationConcurrencyRunner;
use Tests\Support\SchoolBusinessTestDatabase;
use Tests\TestCase;

class PostgresJwtBlacklistTest extends TestCase
{
    public function test_coordinated_cutover_drains_cache_only_workers_and_shares_revocations(): void
    {
        SchoolBusinessTestDatabase::assertIsolated(committedFixtures: true);
        config([
            'cache.default' => 'file',
            'cache.stores.file.path' => storage_path('framework/cache/auth-cutover'),
            'jwt.postgres_blacklist' => true,
            'jwt.secret' => str_repeat('isolated-revocation-test-', 3),
        ]);
        $manager = app(Manager::class);
        $blacklist = $manager->getBlacklist();
        $legacy = $manager->getPayloadFactory()->customClaims(['sub' => 'cutover-legacy'])->make();
        $fresh = $manager->getPayloadFactory()->emptyClaims()->customClaims(['sub' => 'cutover-postgres'])->make();
        $probe = function (string $operation, $payload) use ($manager): Process {
            return new Process(
                [PHP_BINARY, base_path('tests/Support/jwt_revocation_probe.php'), $operation],
                base_path(),
                ['APP_ENV' => 'testing', 'DB_URL' => ''],
                $manager->encode($payload)->get(),
                20,
            );
        };
        $row = fn ($payload) => DB::table('public.jwt_revocations')
            ->where('security_domain', 'shuleos-api')->where('token_digest', $blacklist->getKey($payload));

        try {
            $cacheWorker = $probe('legacy-seed', $legacy)->mustRun();
            $seed = json_decode($cacheWorker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['legacy', 'written'], [$seed['provider'], $seed['status']]);
            $this->assertFalse($row($legacy)->exists());
            $this->assertTrue($cacheWorker->isTerminated());

            $cohort = [];
            foreach ([
                ['postgres-check', $legacy, 'revoked'],
                ['postgres-check', $fresh, 'accepted'],
                ['postgres-revoke', $fresh, 'written'],
                ['postgres-check', $fresh, 'revoked'],
            ] as [$operation, $payload, $status]) {
                $worker = $probe($operation, $payload)->mustRun();
                $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(['postgres', $status], [$result['provider'], $result['status']]);
                $cohort[] = $result;
            }

            $this->assertCount(5, array_unique(array_column([$seed, ...$cohort], 'backend')));
            $this->assertNotSame($cohort[2]['pid'], $cohort[3]['pid']);
            $this->assertTrue($row($legacy)->exists());
            $storage = app('tymon.jwt.provider.storage');
            $this->assertTrue($storage->destroy($legacy['jti']));
            $this->assertNull($storage->get($fresh['jti']));
            $afterCacheRemoval = $probe('postgres-check', $legacy)->mustRun();
            $result = json_decode($afterCacheRemoval->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['postgres', 'revoked'], [$result['provider'], $result['status']]);
        } finally {
            $blacklist->remove($legacy);
            $blacklist->remove($fresh);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_cutover_preserves_legacy_cache_revocations(bool $forever): void
    {
        SchoolBusinessTestDatabase::assertIsolated(committedFixtures: true);
        config([
            'jwt.postgres_blacklist' => true,
            'jwt.secret' => str_repeat('isolated-revocation-test-', 3),
            'jwt.refresh_ttl' => 120,
            'jwt.blacklist_grace_period' => 15,
        ]);
        $this->travelTo(now()->startOfSecond());
        $manager = app(Manager::class);
        $blacklist = $manager->getBlacklist();
        $storage = app('tymon.jwt.provider.storage');
        $legacy = (new Blacklist($storage))->setGracePeriod(15)->setRefreshTTL(120);
        $payload = $manager->getPayloadFactory()->customClaims(['sub' => 'legacy-revocation-test'])->make();
        $entry = DB::table('public.jwt_revocations')
            ->where('security_domain', 'shuleos-api')->where('token_digest', $blacklist->getKey($payload));
        $now = now()->timestamp;

        try {
            $forever ? $legacy->addForever($payload) : $legacy->add($payload);
            $this->assertFalse($entry->exists());
            $this->assertSame($forever, $blacklist->has($payload));
            $row = $entry->sole();
            $this->assertSame($now + ($forever ? 0 : 15), (int) $row->effective_at);
            $deadline = $forever ? PHP_INT_MAX : max($payload['exp'], $payload['iat'] + 120 * 60) + 60;
            $this->assertSame($deadline, (int) $row->retain_until);

            $this->assertTrue($legacy->remove($payload));
            $this->travel(15)->seconds();
            $this->assertTrue($blacklist->has($payload));

            // A later finite revocation must not postpone an existing one or
            // shorten its retention, including an indefinite legacy entry.
            $blacklist->setRefreshTTL(0)->add($payload);
            $row = $entry->sole();
            $this->assertSame($now + ($forever ? 0 : 15), (int) $row->effective_at);
            $this->assertSame($deadline, (int) $row->retain_until);

            $legacy->addForever($payload);
            $this->assertTrue($blacklist->remove($payload));
            $this->assertFalse($legacy->has($payload));
            $this->assertFalse($blacklist->has($payload));
        } finally {
            $this->travelBack();
            $blacklist->remove($payload);
        }
    }

    public function test_concurrent_duplicate_revocations_keep_the_earliest_effective_time_and_latest_deadline(): void
    {
        SchoolBusinessTestDatabase::assertIsolated(committedFixtures: true);
        config([
            'jwt.postgres_blacklist' => true,
            'jwt.secret' => str_repeat('authentication-concurrency-test-', 3),
            'jwt.ttl' => 60,
        ]);
        $manager = app(Manager::class);
        $blacklist = $manager->getBlacklist();
        $payload = $manager->getPayloadFactory()->customClaims(['sub' => 'duplicate-revocation-test'])->make();
        $token = $manager->encode($payload)->get();
        $request = ['scope' => 'jwt-revocation', 'operation' => 'invalidate', 'token' => $token];

        try {
            $race = (new AuthenticationConcurrencyRunner)->run($payload['sub'], [
                [...$request, 'grace' => 0, 'refresh_ttl' => 120],
                [...$request, 'grace' => 30, 'refresh_ttl' => 180],
            ], ordered: true);
            $this->assertTrue($race['contention_verified']);
            $this->assertCount(3, array_unique([$race['parent_pid'], ...$race['worker_pids']]));
            $row = DB::table('public.jwt_revocations')
                ->where('security_domain', 'shuleos-api')->where('token_digest', $blacklist->getKey($payload))->sole();
            $this->assertSame($race['responses'][0]['effective_at'], (int) $row->effective_at);
            $this->assertSame(max($payload['exp'], $payload['iat'] + 180 * 60) + 60, (int) $row->retain_until);
            $this->assertTrue($blacklist->has($payload));
        } finally {
            $blacklist->remove($payload);
        }
    }

    public static function retentionWindows(): array
    {
        return [
            'refresh window dominates' => [10, 120],
            'access window dominates' => [180, 10],
        ];
    }

    #[DataProvider('retentionWindows')]
    public function test_verified_revocation_survives_a_process_boundary(int $ttl, int $refreshTtl): void
    {
        SchoolBusinessTestDatabase::assertIsolated(committedFixtures: true);
        config([
            'jwt.postgres_blacklist' => true,
            'jwt.secret' => str_repeat('isolated-revocation-test-', 3),
            'jwt.ttl' => $ttl,
            'jwt.refresh_ttl' => $refreshTtl,
            'jwt.blacklist_enabled' => true,
            'jwt.blacklist_grace_period' => 0,
        ]);

        $manager = app(Manager::class);
        $blacklist = $manager->getBlacklist();
        $this->assertInstanceOf(PostgresJwtBlacklist::class, $blacklist);
        $payload = $manager->getPayloadFactory()->customClaims(['sub' => 'revocation-test'])->make();
        $token = $manager->encode($payload);

        $probe = function () use ($token): string {
            return (new Process(
                [PHP_BINARY, base_path('tests/Support/jwt_revocation_probe.php')],
                base_path(),
                ['APP_ENV' => 'testing', 'DB_URL' => ''],
                $token->get(),
                20,
            ))->mustRun()->getOutput();
        };

        try {
            $this->assertSame('accepted', $probe());
            $manager->invalidate($token);
            $this->assertSame('revoked', $probe());

            $row = DB::table('public.jwt_revocations')
                ->where('token_digest', hash('sha256', $payload['jti']))->sole();
            $retainUntil = max($payload['exp'], $payload['iat'] + $refreshTtl * 60) + 60;
            $this->assertSame($retainUntil, (int) $row->retain_until);
            $this->travelTo(now()->setTimestamp($retainUntil - 1));
            $this->assertTrue($blacklist->has($payload));
            $this->travelTo(now()->setTimestamp($retainUntil));
            $this->assertFalse($blacklist->has($payload));
        } finally {
            $this->travelBack();
            $blacklist->remove($payload);
        }
    }
}

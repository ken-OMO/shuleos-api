<?php

use App\Services\Auth\PostgresJwtBlacklist;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Exceptions\TokenBlacklistedException;
use PHPOpenSourceSaver\JWTAuth\Manager;
use PHPOpenSourceSaver\JWTAuth\Token;
use Tests\Support\SchoolBusinessTestDatabase;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
SchoolBusinessTestDatabase::assertIsolated(committedFixtures: true);

config([
    'jwt.postgres_blacklist' => ($argv[1] ?? '') !== 'legacy-seed',
    'jwt.secret' => str_repeat('isolated-revocation-test-', 3),
    'jwt.blacklist_enabled' => true,
    'jwt.show_black_list_exception' => true,
]);

if (isset($argv[1])) {
    config([
        'cache.default' => 'file',
        'cache.stores.file.path' => storage_path('framework/cache/auth-cutover'),
        'jwt.blacklist_grace_period' => 0,
    ]);
    $manager = app(Manager::class);
    $token = new Token(stream_get_contents(STDIN));
    $postgres = $manager->getBlacklist() instanceof PostgresJwtBlacklist;
    if ($postgres !== ($argv[1] !== 'legacy-seed')) {
        throw new LogicException('Unexpected blacklist provider.');
    }

    $status = match ($argv[1]) {
        'legacy-seed', 'postgres-revoke' => $manager->invalidate($token) ? 'written' : 'failed',
        'postgres-check' => (static function () use ($manager, $token): string {
            try {
                $manager->decode($token);

                return 'accepted';
            } catch (TokenBlacklistedException) {
                return 'revoked';
            }
        })(),
    };
    echo json_encode([
        'provider' => $postgres ? 'postgres' : 'legacy',
        'status' => $status,
        'pid' => getmypid(),
        'backend' => (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid,
    ], JSON_THROW_ON_ERROR);

    exit;
}

try {
    app(Manager::class)->decode(new Token(stream_get_contents(STDIN)));
    echo 'accepted';
} catch (TokenBlacklistedException) {
    echo 'revoked';
}

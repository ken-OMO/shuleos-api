<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Administrator\AdministratorUserService;
use App\Services\Administrator\SchoolUserInvitationService;
use App\Services\Auth\AccountLockoutService;
use App\Services\Auth\SchoolAdminActivationService;
use App\Services\Platform\PlatformAuthenticationService;
use App\Services\Platform\PlatformOwnerPasswordRecovery;
use App\Services\Platform\SchoolAdminInvitationRecovery;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PHPOpenSourceSaver\JWTAuth\Manager;
use PHPOpenSourceSaver\JWTAuth\Token;

require dirname(__DIR__, 2).'/vendor/autoload.php';

function emitAuthenticationEvent(array $event): void
{
    fwrite(STDOUT, json_encode($event, JSON_THROW_ON_ERROR).PHP_EOL);
    fflush(STDOUT);
}

try {
    $root = dirname(__DIR__, 2);

    if (is_file($root.'/bootstrap/cache/config.php')) {
        throw new RuntimeException('Cached configuration is unsafe.');
    }

    if (
        getenv('APP_ENV') !== 'testing'
        || getenv('DB_CONNECTION') !== 'pgsql'
        || getenv('DB_DATABASE') !== 'shuleos_assessment_fk_test'
        || (string) getenv('DB_URL') !== ''
        || (string) getenv('DATABASE_URL') !== ''
    ) {
        throw new RuntimeException('Unsafe worker environment.');
    }

    $app = require $root.'/bootstrap/app.php';

    $app->make(ConsoleKernel::class)->bootstrap();

    config([
        'database.default' => 'pgsql',
        'database.connections.pgsql.database' => 'shuleos_assessment_fk_test',
        'database.connections.pgsql.url' => null,
        'cache.default' => 'array',
        'session.driver' => 'array',
        'queue.default' => 'sync',
        'mail.default' => 'array',
        'jwt.secret' => str_repeat('authentication-concurrency-test-', 3),
        'jwt.ttl' => 60,
        'jwt.blacklist_enabled' => true,
        'app.debug' => false,
    ]);

    DB::purge('pgsql');

    if (
        ! $app->environment('testing')
        || DB::connection()->getDriverName() !== 'pgsql'
        || DB::connection()->getDatabaseName() !== 'shuleos_assessment_fk_test'
        || DB::selectOne('select current_database() as name')->name !== 'shuleos_assessment_fk_test'
        || DB::transactionLevel() !== 0
    ) {
        throw new RuntimeException('Unsafe worker database.');
    }

    DB::statement("SET lock_timeout = '15s'");
    DB::statement("SET statement_timeout = '20s'");

    $pid = (int) DB::selectOne(
        'select pg_backend_pid() as pid'
    )->pid;

    $input = fgets(STDIN);

    if ($input === false) {
        throw new RuntimeException('Missing worker input.');
    }

    $payload = json_decode(
        $input,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (! is_array($payload)) {
        throw new RuntimeException('Invalid worker payload.');
    }

    if (($payload['scope'] ?? null) === 'auth008-delivery') {
        $user = User::query()->findOrFail($payload['target_id']);
        if (! str_starts_with($user->username, 'auth-race-') || $payload['hold_commit'] !== false) {
            throw new RuntimeException('Invalid delivery race fixture.');
        }

        $challengeId = null;
        Mail::shouldReceive('to')->once()->with($user->email)->andReturnSelf();
        Mail::shouldReceive('send')->once()->andReturnUsing(function () use ($user, $pid, &$challengeId): void {
            $challengeId = DB::table('authentication_challenges')
                ->where('user_id', $user->id)->whereNull('consumed_at')->sole()->id;
            if (DB::transactionLevel() !== 0) {
                throw new LogicException('The delivery challenge must already be committed.');
            }
            emitAuthenticationEvent(['event' => 'ready', 'pid' => $pid]);
            if (trim((string) fgets(STDIN)) !== 'start') {
                throw new LogicException('Invalid delivery resume command.');
            }
        });

        $password = 'Correct#Concurrency99';
        $request = Request::create('/activation', 'POST', ['password' => $password]);
        try {
            if ($user->school_id === null) {
                $app->make(PlatformAuthenticationService::class)->begin($user->email, $password, $request);
            } else {
                $app->make(SchoolAdminActivationService::class)->begin($user, $request);
            }
            $rejected = false;
        } catch (RuntimeException $exception) {
            $expected = $user->school_id === null ? 'Authentication failed.' : 'Activation failed.';
            if ($challengeId === null || $exception->getMessage() !== $expected) {
                throw $exception;
            }
            $rejected = true;
        }
        emitAuthenticationEvent([
            'event' => 'result', 'pid' => $pid, 'rejected' => $rejected, 'challenge_id' => $challengeId,
        ]);
        exit(0);
    }

    if (($payload['scope'] ?? null) === 'auth008-credential-writer') {
        $user = User::query()->findOrFail($payload['target_id']);
        if (! str_starts_with($user->username, 'auth-race-') || $payload['hold_commit'] !== true) {
            throw new RuntimeException('Invalid credential race fixture.');
        }
        $actor = isset($payload['actor_id']) ? User::query()->findOrFail($payload['actor_id']) : null;
        if ($actor && ! str_starts_with($actor->username, 'auth008-actor-')) {
            throw new RuntimeException('Invalid credential race actor.');
        }
        Mail::fake();
        emitAuthenticationEvent(['event' => 'ready', 'pid' => $pid]);
        if (trim((string) fgets(STDIN)) !== 'start') {
            throw new RuntimeException('Invalid credential race start.');
        }
        DB::beginTransaction();
        try {
            match ($payload['operation']) {
                'recover' => $app->make(PlatformOwnerPasswordRecovery::class)
                    ->recover($user->email, 'Recover#AuthenticationPassword2026'),
                'platform-reissue' => $app->make(SchoolAdminInvitationRecovery::class)->resend($actor, $user->school_id, $user->id),
                'school-reissue' => $app->make(SchoolUserInvitationService::class)->resend($actor, $user->id),
            };
            $challenge = DB::table('authentication_challenges')->where('user_id', $user->id)->sole();
            $current = $user->fresh();
            if (DB::transactionLevel() !== 1 || $challenge->consumed_at === null) {
                throw new RuntimeException('Credential writer did not consume its challenge in the held transaction.');
            }
            $result = [
                'pid' => $pid, 'challenge_id' => $challenge->id, 'generation' => $current->auth_generation,
            ];
            emitAuthenticationEvent(['event' => 'applied', ...$result]);
            if (trim((string) fgets(STDIN)) !== 'commit') {
                throw new RuntimeException('Credential writer commit not authorized.');
            }
            DB::commit();
            emitAuthenticationEvent(['event' => 'result', ...$result]);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        exit(0);
    }

    if (($payload['scope'] ?? null) === 'challenge-lock-order') {
        $service = match ($payload['tenant']) {
            'school' => $app->make(SchoolAdminActivationService::class),
            'platform' => $app->make(PlatformAuthenticationService::class),
        };
        $clockAdvanced = false;
        Carbon::setTestNow(Carbon::parse($payload['before']));
        if ($payload['expire']) {
            DB::listen(static function (QueryExecuted $query) use ($payload, &$clockAdvanced): void {
                if (! $clockAdvanced && str_contains($query->sql, 'from "users"')
                    && str_contains($query->sql, 'for update')) {
                    $clockAdvanced = true;
                    Carbon::setTestNow(Carbon::parse($payload['after']));
                }
            });
        }
        emitAuthenticationEvent(['event' => 'ready', 'pid' => $pid]);
        if (trim((string) fgets(STDIN)) !== 'start') {
            throw new RuntimeException('Invalid challenge race start.');
        }
        try {
            $request = Request::create('/activation', 'POST');
            $challengeId = $payload['challenge_id'];
            $nonce = $payload['nonce'];
            if ($payload['purpose'] === 'first_login') {
                $service->verifyOtp($challengeId, $nonce, '000000', $request);
            } elseif ($service instanceof SchoolAdminActivationService) {
                $service->activate($challengeId, $nonce, 'New#AuthenticationPassword2026', $request);
            } else {
                $service->activateFirstLogin($challengeId, $nonce, 'New#AuthenticationPassword2026', $request);
            }
            $accepted = true;
        } catch (RuntimeException $exception) {
            $expectedFailure = $payload['purpose'] === 'first_login' ? 'Verification failed.' : 'Activation failed.';
            if ($exception->getMessage() !== $expectedFailure) {
                throw $exception;
            }
            $accepted = false;
        } finally {
            Carbon::setTestNow();
        }
        emitAuthenticationEvent([
            'event' => 'result', 'pid' => $pid, 'accepted' => $accepted, 'clock_advanced' => $clockAdvanced,
        ]);
        exit(0);
    }

    if (($payload['scope'] ?? null) === 'ul08') {
        $operation = $payload['operation'] ?? null;
        if (! in_array($operation, ['unlock', 'failure', 'success'], true)
            || ! is_bool($payload['hold_commit'] ?? null)) {
            throw new RuntimeException('Invalid ordered operation.');
        }
        $target = User::query()->findOrFail($payload['target_id']);
        if (! str_starts_with($target->username, 'auth-race-') || ! $target->school_id) {
            throw new RuntimeException('Invalid ordered fixture.');
        }
        $lockout = $app->make(AccountLockoutService::class);
        $actor = null;
        if ($operation === 'unlock') {
            $actor = User::query()->findOrFail($payload['actor_id']);
            if ($actor->school_id !== $target->school_id || ! str_starts_with($actor->username, 'ul08-admin-')) {
                throw new RuntimeException('Invalid administrator fixture.');
            }
        } else {
            $correct = Hash::check($payload['password'], $target->password_hash);
            if (! $lockout->canAttempt($target) || $correct !== ($operation === 'success')) {
                throw new RuntimeException('Authentication admission failed.');
            }
        }
        emitAuthenticationEvent(['event' => 'ready', 'pid' => $pid]);
        if (trim((string) fgets(STDIN)) !== 'start') {
            throw new RuntimeException('Invalid ordered start.');
        }
        DB::beginTransaction();
        try {
            $accepted = match ($operation) {
                'unlock' => $app->make(AdministratorUserService::class)
                    ->action($actor, $target->id, 'unlock')->id === $target->id,
                'failure' => $lockout->recordFailure($target),
                'success' => $lockout->recordSuccessfulLogin($target) !== null,
            };
            if (! $accepted || DB::transactionLevel() !== 1) {
                throw new RuntimeException('Ordered operation rejected or transaction lost.');
            }
            $state = DB::table('users')->where('id', $target->id)->first();
            $result = [
                'pid' => $pid,
                'operation' => $operation,
                'attempts' => (int) $state->failed_login_attempts,
                'locked_until' => $state->account_locked_until,
                'last_login' => $state->last_login,
                'last_failed_login' => $state->last_failed_login,
            ];
            if ($payload['hold_commit']) {
                emitAuthenticationEvent(['event' => 'applied', ...$result]);
                if (trim((string) fgets(STDIN)) !== 'commit') {
                    throw new RuntimeException('Ordered commit not authorized.');
                }
            }
            DB::commit();
            emitAuthenticationEvent(['event' => 'result', ...$result]);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        exit(0);
    }

    if (($payload['scope'] ?? null) === 'jwt-revocation') {
        $operation = $payload['operation'] ?? null;
        if (! in_array($operation, ['refresh', 'logout', 'invalidate'], true)
            || ! is_bool($payload['hold_commit'] ?? null)) {
            throw new RuntimeException('Invalid JWT race operation.');
        }
        config([
            'jwt.postgres_blacklist' => true,
            'jwt.blacklist_grace_period' => $payload['grace'] ?? 0,
            'jwt.refresh_ttl' => $payload['refresh_ttl'] ?? config('jwt.refresh_ttl'),
        ]);
        emitAuthenticationEvent(['event' => 'ready', 'pid' => $pid]);
        if (trim((string) fgets(STDIN)) !== 'start') {
            throw new RuntimeException('Invalid JWT race start.');
        }

        DB::beginTransaction();
        try {
            if ($operation === 'invalidate') {
                $manager = $app->make(Manager::class);
                $token = new Token($payload['token']);
                $claims = $manager->decode($token, false);
                $manager->invalidate($token);
                $effectiveAt = DB::table('public.jwt_revocations')
                    ->where('security_domain', 'shuleos-api')
                    ->where('token_digest', $manager->getBlacklist()->getKey($claims))
                    ->sole()->effective_at;
                $result = ['pid' => $pid, 'effective_at' => (int) $effectiveAt];
            } else {
                $kernel = $app->make(HttpKernel::class);
                $request = Request::create('/api/auth/'.$operation, 'POST', server: [
                    'HTTP_ACCEPT' => 'application/json',
                    'HTTP_AUTHORIZATION' => 'Bearer '.$payload['token'],
                ]);
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);
                $body = json_decode($response->getContent(), true);
                $result = [
                    'pid' => $pid,
                    'status' => $response->getStatusCode(),
                    'token' => data_get($body, 'token') ?? data_get($body, 'data.token'),
                ];
            }
            if ($payload['hold_commit']) {
                emitAuthenticationEvent(['event' => 'applied', 'pid' => $pid]);
                if (trim((string) fgets(STDIN)) !== 'commit') {
                    throw new RuntimeException('JWT race commit not authorized.');
                }
            }
            DB::commit();
            emitAuthenticationEvent(['event' => 'result', ...$result]);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        exit(0);
    }

    $scope = $payload['scope'] ?? null;
    $identifier = $payload['identifier'] ?? null;
    $password = $payload['password'] ?? null;

    if (
        ! in_array($scope, ['school', 'platform'], true)
        || ! is_string($identifier)
        || ! is_string($password)
        || $identifier === ''
        || $password === ''
    ) {
        throw new RuntimeException('Invalid authentication request.');
    }

    $uri = $scope === 'school'
        ? '/api/auth/login'
        : '/api/platform/auth/login';

    $credentials = $scope === 'school'
        ? ['username' => $identifier, 'password' => $password]
        : ['identifier' => $identifier, 'password' => $password];

    emitAuthenticationEvent([
        'event' => 'ready',
        'pid' => $pid,
    ]);

    $command = fgets(STDIN);

    if ($command === false || trim($command) !== 'start') {
        throw new RuntimeException('Invalid start command.');
    }

    $request = Request::create(
        $uri,
        'POST',
        [],
        [],
        [],
        [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
        ],
        json_encode($credentials, JSON_THROW_ON_ERROR)
    );

    $kernel = $app->make(HttpKernel::class);

    $response = $kernel->handle($request);

    $kernel->terminate($request, $response);

    $body = json_decode($response->getContent(), true);

    emitAuthenticationEvent([
        'event' => 'result',
        'pid' => $pid,
        'status' => $response->getStatusCode(),
        'success' => data_get($body, 'success'),
        'token_present' => filled(data_get($body, 'token'))
            || filled(data_get($body, 'data.token')),
    ]);

    exit(0);
} catch (Throwable $exception) {
    emitAuthenticationEvent([
        'event' => 'error',
        'type' => get_class($exception),
    ]);

    exit(1);
}

<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\AuthController;
use App\Services\Auth\AuthContextService;
use App\Services\Auth\AuthenticationJwtClaims;
use App\Services\Auth\PlatformSessionService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Symfony\Component\HttpFoundation\Response;

class JwtMiddleware
{
    public function __construct(
        private AuthContextService $authContext,
        private PlatformSessionService $platformSessions
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {

            JWTAuth::unsetToken();
            JWTAuth::customClaims([]);
            JWTAuth::manager()->setRefreshFlow(false)->customClaims([]);
            JWTAuth::factory()->setRefreshFlow(false)->customClaims([])->emptyClaims();

            JWTAuth::parseToken();

            $token = JWTAuth::getToken();

            // Reject malformed claims before vendor parsing.
            $claims = AuthenticationJwtClaims::fromUnverifiedToken((string) $token);

            AuthenticationJwtClaims::assertValidIdentity($claims);

            // Verify the exact token before resolving any account.
            JWTAuth::setToken($token)->getPayload();

            if (! $user = JWTAuth::setToken($token)->authenticate()) {
                throw new AuthenticationException('Unauthenticated.');
            }

            AuthenticationJwtClaims::assertMatchesUser($claims, $user);

            $this->authContext->assertAccessible($user);

            if ($user->school_id === null) {
                $this->platformSessions->requireActive(
                    $user,
                    $claims['jti']
                );
            }
            if (($user->requiresPasswordReset()
                || $user->temporaryPasswordExpired())
                && ! $this->isLogoutRequest($request)) {
                throw new AuthenticationException('Unauthenticated.');
            }

            $request->setUserResolver(fn () => $user);

        } catch (AuthorizationException) {
            return response()->json(['success' => false, 'message' => 'Access is unavailable.'], 403);

        } catch (AuthenticationException) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);

        } catch (JWTException) {

            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);

        }

        return $next($request);
    }

    private function isLogoutRequest(Request $request): bool
    {
        $route = $request->route();

        return $route !== null
            && $request->isMethod('POST')
            && $route->uri() === 'api/auth/logout'
            && $route->getActionName() === AuthController::class.'@logout';
    }
}

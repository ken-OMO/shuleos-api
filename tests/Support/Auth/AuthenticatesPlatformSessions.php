<?php

namespace Tests\Support\Auth;

use App\Mail\PlatformLoginOtpMail;
use App\Models\AuthenticationSession;
use App\Models\User;
use App\Services\Auth\PlatformSessionService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

trait AuthenticatesPlatformSessions
{
    protected function issueTrackedPlatformFixtureToken(User $user): string
    {
        $this->assertNull($user->school_id);
        $token = JWTAuth::fromUser($user);
        $jti = JWTAuth::setToken($token)->getPayload()['jti'];
        $this->assertIsString($jti);
        AuthenticationSession::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'token_jti_hash' => app(PlatformSessionService::class)->fingerprint($jti),
            'authenticated_at' => now(),
            'last_seen_at' => now(),
        ]);
        JWTAuth::unsetToken();

        return $token;
    }

    protected function issuePlatformBusinessToken(User $user, string $password): string
    {
        $this->assertNull($user->school_id);
        Mail::fake();

        $login = $this->postJson('/api/platform/auth/login', [
            'identifier' => $user->email,
            'password' => $password,
        ])->assertStatus(202)
            ->assertJsonMissingPath('data.token');

        Mail::assertSent(PlatformLoginOtpMail::class, 1);
        $otp = Mail::sent(PlatformLoginOtpMail::class)->sole()->otp;
        $this->assertIsString($otp);
        $this->assertNotEmpty($otp);

        $response = $this->postJson('/api/platform/auth/verify-otp', [
            'challenge_id' => $login->json('data.challenge_id'),
            'challenge_token' => $login->json('data.challenge_token'),
            'otp' => $otp,
        ])->assertOk()
            ->assertJsonPath('data.authenticated', true);

        $token = $response->json('data.token');
        $sessionId = $response->json('data.session_id');
        $this->assertIsString($token);
        $this->assertNotEmpty($token);
        $this->assertIsString($sessionId);
        $this->assertTrue(Str::isUuid($sessionId));
        $this->assertDatabaseHas('authentication_sessions', [
            'id' => $sessionId,
            'user_id' => $user->id,
            'school_id' => null,
            'revoked_at' => null,
        ]);

        return $token;
    }
}

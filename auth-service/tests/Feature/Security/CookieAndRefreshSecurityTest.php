<?php

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CookieAndRefreshSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createVerifiedUser(): User
    {
        return User::factory()->create([
            'email' => 'cookie-sec@example.com',
            'password' => Hash::make('Password123!'),
            'email_verified_at' => now(),
            'is_active' => true,
            'role' => 'organization',
        ]);
    }

    public function test_login_issues_httponly_refresh_cookie_and_refresh_rotates_and_detects_reuse(): void
    {
        $user = $this->createVerifiedUser();

        // 1. Login -> receives HttpOnly refresh cookie + no-store header
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertOk();

        $loginRes->assertHeader('Pragma', 'no-cache');
        $cookies = collect($loginRes->headers->getCookies())->keyBy(fn ($c) => $c->getName());
        $this->assertTrue($cookies->has('cb_refresh'));

        $refreshCookie = $cookies->get('cb_refresh');
        $this->assertTrue($refreshCookie->isHttpOnly());
        $this->assertSame('/', $refreshCookie->getPath());
        $this->assertSame('lax', strtolower((string) $refreshCookie->getSameSite()));
        $firstRefreshValue = (string) $refreshCookie->getValue();
        $this->assertStringStartsWith('rt_', $firstRefreshValue);

        // 2. Refresh using ONLY the HttpOnly cookie (no body refresh_token) -> rotates & sets new cookie
        $refreshRes = $this->withCredentials()
            ->withUnencryptedCookie('cb_refresh', $firstRefreshValue)
            ->postJson('/api/v1/auth/refresh', [])
            ->assertOk();

        $rotatedCookies = collect($refreshRes->headers->getCookies())->keyBy(fn ($c) => $c->getName());
        $this->assertTrue($rotatedCookies->has('cb_refresh'));
        $secondRefreshValue = (string) $rotatedCookies->get('cb_refresh')->getValue();
        $this->assertNotSame($firstRefreshValue, $secondRefreshValue);
        $this->assertTrue($rotatedCookies->get('cb_refresh')->isHttpOnly());

        // 3. Reuse attack: replaying old refresh token MUST fail (401), revoke session, and clear cookie
        $reuseRes = $this->withCredentials()
            ->withUnencryptedCookie('cb_refresh', $firstRefreshValue)
            ->postJson('/api/v1/auth/refresh', [])
            ->assertUnauthorized();

        $clearedCookies = collect($reuseRes->headers->getCookies())->keyBy(fn ($c) => $c->getName());
        $this->assertTrue($clearedCookies->has('cb_refresh'));
        $this->assertLessThanOrEqual(time(), $clearedCookies->get('cb_refresh')->getExpiresTime());

        // The second (rotated) token in the compromised family must now also be rejected
        $this->withCredentials()
            ->withUnencryptedCookie('cb_refresh', $secondRefreshValue)
            ->postJson('/api/v1/auth/refresh', [])
            ->assertUnauthorized();
    }

    public function test_logout_revokes_session_and_clears_httponly_refresh_cookie(): void
    {
        $user = $this->createVerifiedUser();

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertOk();

        $accessToken = (string) $loginRes->json('access_token');
        $sessionUuid = (string) $loginRes->json('session_uuid');

        $logoutRes = $this->withHeader('Authorization', 'Bearer '.$accessToken)
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $cleared = collect($logoutRes->headers->getCookies())->keyBy(fn ($c) => $c->getName());
        $this->assertTrue($cleared->has('cb_refresh'));
        $this->assertTrue($cleared->has('__Host-cb_refresh'));
        $this->assertLessThanOrEqual(time(), $cleared->get('cb_refresh')->getExpiresTime());

        $session = DB::table('user_sessions')->where('uuid', $sessionUuid)->first();
        $this->assertNotNull($session);
        $this->assertNotNull($session->revoked_at);
    }

    public function test_cors_config_uses_explicit_origins_methods_and_headers_with_credentials(): void
    {
        $cors = config('cors');

        $this->assertTrue((bool) $cors['supports_credentials']);
        $this->assertNotContains('*', $cors['allowed_origins']);
        $this->assertNotContains('*', $cors['allowed_methods']);
        $this->assertNotContains('*', $cors['allowed_headers']);
        $this->assertContains('X-XSRF-TOKEN', $cors['allowed_headers']);
        $this->assertContains('Authorization', $cors['allowed_headers']);
        $this->assertContains('sanctum/csrf-cookie', $cors['paths']);
    }
}

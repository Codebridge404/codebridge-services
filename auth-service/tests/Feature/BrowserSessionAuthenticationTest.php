<?php

namespace Tests\Feature;

use App\Models\Auth\User;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Tests\TestCase;

class BrowserSessionAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('auth_attempt:'.sha1('127.0.0.1|spa@codebridge.dev'));
        RateLimiter::clear('auth_attempt:'.sha1('127.0.0.1|mfa@codebridge.dev'));
        RateLimiter::clear('auth_attempt:'.sha1('127.0.0.1|flutter@codebridge.dev'));
    }

    private function createVerifiedUser(string $email, array $overrides = []): User
    {
        return User::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'name' => 'SPA Test User',
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'email_verified_at' => now(),
            'is_active' => true,
            'role' => 'admin',
        ], $overrides));
    }

    private function spaHeaders(?string $xsrfToken = null): array
    {
        $headers = [
            'Origin' => 'http://localhost:3000',
            'Referer' => 'http://localhost:3000/login',
            'Accept' => 'application/json',
        ];
        if ($xsrfToken !== null) {
            $headers['X-XSRF-TOKEN'] = $xsrfToken;
        }

        return $headers;
    }

    public function test_sanctum_csrf_cookie_endpoint_issues_xsrf_token(): void
    {
        $response = $this->withHeaders($this->spaHeaders())
            ->get('/sanctum/csrf-cookie');

        $response->assertStatus(204);
        $response->assertCookie('XSRF-TOKEN');

        $tokenRes = $this->withHeaders($this->spaHeaders())
            ->getJson('/api/v1/auth/csrf-token');

        $tokenRes->assertStatus(200)
            ->assertJsonPath('status', 'success');
        $this->assertNotEmpty($tokenRes->json('csrf_token'));
    }

    public function test_stateful_spa_middleware_and_csrf_protection_are_configured(): void
    {
        $router = app('router');
        $apiMiddleware = $router->getMiddlewareGroups()['api'] ?? [];
        $this->assertContains(
            EnsureFrontendRequestsAreStateful::class,
            $apiMiddleware
        );

        $statefulRequest = Request::create('/api/v1/auth/login', 'POST', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:3000',
            'HTTP_REFERER' => 'http://localhost:3000/login',
        ]);
        $this->assertTrue(
            EnsureFrontendRequestsAreStateful::fromFrontend($statefulRequest)
        );
    }

    public function test_stateful_spa_login_persists_session_cookie_and_logout_invalidates_it(): void
    {
        $this->createVerifiedUser('spa@codebridge.dev');

        // 1. Handshake for CSRF cookie
        $csrfResponse = $this->withHeaders($this->spaHeaders())
            ->get('/sanctum/csrf-cookie');
        $csrfResponse->assertStatus(204);

        $xsrfCookie = collect($csrfResponse->headers->getCookies())
            ->first(fn ($c) => $c->getName() === 'XSRF-TOKEN');
        $this->assertNotNull($xsrfCookie);
        $xsrfToken = urldecode($xsrfCookie->getValue());

        // 2. Login via stateful SPA request
        $loginResponse = $this->withHeaders($this->spaHeaders($xsrfToken))
            ->postJson('/api/v1/auth/login', [
                'email' => 'spa@codebridge.dev',
                'password' => 'Password123!',
            ]);

        $loginResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('user.email', 'spa@codebridge.dev');

        $this->assertAuthenticated('web');

        // 3. Access /api/v1/me using session only (no Authorization Bearer header)
        $meResponse = $this->withHeaders($this->spaHeaders())
            ->getJson('/api/v1/me');
        $meResponse->assertStatus(200)
            ->assertJsonPath('user.email', 'spa@codebridge.dev');

        // Refresh XSRF token from login response cookie if rotated
        $postLoginXsrf = collect($loginResponse->headers->getCookies())
            ->first(fn ($c) => $c->getName() === 'XSRF-TOKEN');
        $logoutXsrf = $postLoginXsrf ? urldecode($postLoginXsrf->getValue()) : $xsrfToken;

        // 4. Logout invalidates web session
        $logoutResponse = $this->withHeaders($this->spaHeaders($logoutXsrf))
            ->postJson('/api/v1/auth/logout');
        $logoutResponse->assertStatus(200);

        $this->assertGuest('web');
    }

    public function test_failed_spa_login_does_not_create_session(): void
    {
        $this->createVerifiedUser('spa@codebridge.dev');

        $csrfResponse = $this->withHeaders($this->spaHeaders())->get('/sanctum/csrf-cookie');
        $xsrfCookie = collect($csrfResponse->headers->getCookies())
            ->first(fn ($c) => $c->getName() === 'XSRF-TOKEN');
        $xsrfToken = urldecode($xsrfCookie->getValue());

        $response = $this->withHeaders($this->spaHeaders($xsrfToken))
            ->postJson('/api/v1/auth/login', [
                'email' => 'spa@codebridge.dev',
                'password' => 'WrongPassword!',
            ]);

        $response->assertStatus(422);
        $this->assertGuest('web');
    }

    public function test_mfa_must_complete_before_creating_authenticated_spa_session(): void
    {
        $twoFactorService = app(TwoFactorService::class);
        $secret = $twoFactorService->generateSecretKey();

        $mfaUser = $this->createVerifiedUser('mfa@codebridge.dev', [
            'two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
        ]);
        $twoFactorService->storeSecret($mfaUser, $secret);

        $csrfResponse = $this->withHeaders($this->spaHeaders())->get('/sanctum/csrf-cookie');
        $xsrfCookie = collect($csrfResponse->headers->getCookies())
            ->first(fn ($c) => $c->getName() === 'XSRF-TOKEN');
        $xsrfToken = urldecode($xsrfCookie->getValue());

        // Step 1: password login returns TWO_FACTOR_REQUIRED, guest on web guard
        $step1 = $this->withHeaders($this->spaHeaders($xsrfToken))
            ->postJson('/api/v1/auth/login', [
                'email' => 'mfa@codebridge.dev',
                'password' => 'Password123!',
            ]);

        $step1->assertStatus(403)
            ->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
        $this->assertGuest('web');

        $challengeId = $step1->json('challenge_id');
        $this->assertNotEmpty($challengeId);

        // Step 2: complete 2FA challenge -> authenticates web guard
        $validCode = $twoFactorService->calculateCode($secret);
        $step2 = $this->withHeaders($this->spaHeaders($xsrfToken))
            ->postJson('/api/v1/auth/2fa/challenge', [
                'challenge_id' => $challengeId,
                'code' => $validCode,
            ]);

        $step2->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('user.email', 'mfa@codebridge.dev');
        $this->assertAuthenticated('web');
    }

    public function test_stateless_flutter_jwt_authentication_remains_functional(): void
    {
        $this->createVerifiedUser('flutter@codebridge.dev');

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'flutter@codebridge.dev',
            'password' => 'Password123!',
        ]);

        $loginResponse->assertStatus(200);
        $accessToken = $loginResponse->json('access_token');
        $this->assertNotEmpty($accessToken);

        $meResponse = $this->withHeaders([
            'Authorization' => "Bearer {$accessToken}",
        ])->getJson('/api/v1/me');

        $meResponse->assertStatus(200)
            ->assertJsonPath('user.email', 'flutter@codebridge.dev');
    }
}

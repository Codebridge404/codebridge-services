<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\DeprecatedRouteMiddleware;
use App\Models\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DebugRoutesAndAliasDeprecationTest extends TestCase
{
    use RefreshDatabase;

    public function test_debug_and_preview_routes_return_404_in_testing_environment(): void
    {
        $this->get('/api/v1/auth/passkey-test')->assertNotFound();
        $this->get('/api/v1/auth/email/template-preview')->assertNotFound();
        $this->get('/docs/api/passkey-test')->assertNotFound();
        $this->get('/docs/passkey-test')->assertNotFound();
    }

    public function test_debug_and_preview_routes_are_not_registered_when_booted_in_production(): void
    {
        $process = new Process(
            ['php', 'artisan', 'route:list', '--json'],
            base_path(),
            array_merge($_ENV, [
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
            ])
        );
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

        $routes = json_decode($process->getOutput(), true);
        $this->assertIsArray($routes);

        $uris = array_column($routes, 'uri');
        $this->assertNotContains('api/v1/auth/passkey-test', $uris);
        $this->assertNotContains('api/v1/auth/email/template-preview', $uris);
        $this->assertNotContains('docs/api/passkey-test', $uris);
        $this->assertNotContains('docs/passkey-test', $uris);
    }

    public function test_passkey_test_routes_use_controller_action_instead_of_closure(): void
    {
        $passkeyApiRoute = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === 'api/v1/auth/passkey-test');

        $this->assertNotNull($passkeyApiRoute);
        $this->assertStringContainsString('PasskeyController@testPage', $passkeyApiRoute->getActionName());
    }

    public function test_deprecated_auth_two_factor_challenge_alias_returns_rfc9745_headers_and_cors_exposure(): void
    {
        $aliasResponse = $this->withHeaders([
            'Origin' => 'http://localhost:3000',
        ])->postJson('/api/v1/auth/two-factor/challenge', []);

        $deprecationHeader = (string) $aliasResponse->headers->get('Deprecation');
        $this->assertMatchesRegularExpression('/^@\d+$/', $deprecationHeader);
        $this->assertSame(DeprecatedRouteMiddleware::DEFAULT_DEPRECATION, $deprecationHeader);
        $aliasResponse->assertHeader('Sunset', DeprecatedRouteMiddleware::DEFAULT_SUNSET);
        $aliasResponse->assertHeader('X-Deprecated-Replacement', '/api/v1/auth/2fa/challenge');
        $this->assertStringContainsString(
            '</api/v1/auth/2fa/challenge>; rel="successor-version"',
            (string) $aliasResponse->headers->get('Link')
        );

        $exposedHeaders = strtolower((string) $aliasResponse->headers->get('Access-Control-Expose-Headers'));
        $this->assertStringContainsString('deprecation', $exposedHeaders);
        $this->assertStringContainsString('sunset', $exposedHeaders);
        $this->assertStringContainsString('link', $exposedHeaders);
        $this->assertStringContainsString('x-deprecated-replacement', $exposedHeaders);

        $canonicalResponse = $this->postJson('/api/v1/auth/2fa/challenge', []);
        $this->assertNull($canonicalResponse->headers->get('Deprecation'));
        $this->assertNull($canonicalResponse->headers->get('Sunset'));
        $this->assertNull($canonicalResponse->headers->get('X-Deprecated-Replacement'));
    }

    public function test_deprecated_email_create_link_alias_returns_rfc9745_headers(): void
    {
        $aliasResponse = $this->postJson('/api/v1/auth/email/create-link', []);
        $aliasResponse->assertHeader('Deprecation', DeprecatedRouteMiddleware::DEFAULT_DEPRECATION);
        $aliasResponse->assertHeader('Sunset', DeprecatedRouteMiddleware::DEFAULT_SUNSET);
        $aliasResponse->assertHeader('X-Deprecated-Replacement', '/api/v1/auth/email/send-link');

        $canonicalResponse = $this->postJson('/api/v1/auth/email/send-link', []);
        $this->assertNull($canonicalResponse->headers->get('Deprecation'));
        $this->assertNull($canonicalResponse->headers->get('X-Deprecated-Replacement'));
    }

    public function test_deprecated_upload_profile_and_meeting_room_issue_aliases_resolve_parameters(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Alias Test Org',
            'slug' => 'alias-test-org',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = User::factory()->inWorkspace()->create([
            'role' => 'admin',
            'tenant_id' => $tenantId,
        ]);
        Sanctum::actingAs($user, ['*']);

        $uploadAlias = $this->postJson('/api/v1/auth/upload-profile', []);
        $uploadAlias->assertHeader('Deprecation', DeprecatedRouteMiddleware::DEFAULT_DEPRECATION);
        $uploadAlias->assertHeader('X-Deprecated-Replacement', '/api/v1/auth/profile/avatar');

        $roomRes = $this->postJson('/api/v1/meeting-rooms', [
            'name' => 'Alias Room',
            'code' => 'ALIAS-01',
            'capacity' => 8,
            'floor' => 'Floor 1',
            'status' => 'active',
        ])->assertStatus(201);
        $roomId = $roomRes->json('data.id');
        $expectedCanonical = "/api/v1/meeting-rooms/{$roomId}/issues";

        $meetingIssueAlias = $this->postJson("/api/v1/meetings/rooms/{$roomId}/issues", [
            'category' => 'audio_visual',
            'priority' => 'low',
            'description' => 'Check deprecation header',
        ])->assertStatus(201);

        $meetingIssueAlias->assertHeader('Deprecation', DeprecatedRouteMiddleware::DEFAULT_DEPRECATION);
        $meetingIssueAlias->assertHeader('Sunset', DeprecatedRouteMiddleware::DEFAULT_SUNSET);
        $meetingIssueAlias->assertHeader('X-Deprecated-Replacement', $expectedCanonical);
        $this->assertStringContainsString(
            "<{$expectedCanonical}>; rel=\"successor-version\"",
            (string) $meetingIssueAlias->headers->get('Link')
        );
        $this->assertStringNotContainsString('{roomId}', (string) $meetingIssueAlias->headers->get('X-Deprecated-Replacement'));

        $canonicalIssue = $this->postJson($expectedCanonical, [
            'category' => 'audio_visual',
            'priority' => 'low',
            'description' => 'Canonical endpoint has no deprecation headers',
        ])->assertStatus(201);
        $this->assertNull($canonicalIssue->headers->get('Deprecation'));
        $this->assertNull($canonicalIssue->headers->get('X-Deprecated-Replacement'));
    }
}

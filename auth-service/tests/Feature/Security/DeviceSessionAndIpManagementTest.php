<?php

namespace Tests\Feature\Security;

use App\Models\Auth\RefreshToken;
use App\Models\Auth\SessionIpHistory;
use App\Models\Auth\User;
use App\Models\Auth\UserSession;
use App\Models\Organization\Tenant;
use App\Models\Organization\TenantUser;
use App\Models\Security\ApiClient;
use App\Models\Security\SecurityEvent;
use App\Services\ClientIpResolver;
use App\Services\DeviceSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DeviceSessionAndIpManagementTest extends TestCase
{
    use RefreshDatabase;

    private ApiClient $client;

    private Tenant $tenantA;

    private Tenant $tenantB;

    private User $userA;

    private User $userB;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = ApiClient::create([
            'name' => 'CodeBridge Web App',
            'client_key' => 'test_web_client_key_001',
            'client_type' => 'web',
            'is_active' => true,
        ]);

        $this->tenantA = Tenant::create([
            'name' => 'Tenant Alpha',
            'slug' => 'tenant-alpha',
            'status' => 'active',
        ]);

        $this->tenantB = Tenant::create([
            'name' => 'Tenant Beta',
            'slug' => 'tenant-beta',
            'status' => 'active',
        ]);

        $this->userA = User::create([
            'name' => 'Alice Alpha',
            'email' => 'alice@alpha.test',
            'password' => Hash::make('Password123!'),
            'role' => 'organization',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);

        $this->userB = User::create([
            'name' => 'Bob Beta',
            'email' => 'bob@beta.test',
            'password' => Hash::make('Password123!'),
            'role' => 'organization',
            'tenant_id' => $this->tenantB->id,
            'is_active' => true,
        ]);

        $this->superAdmin = User::create([
            'name' => 'Platform Super Admin',
            'email' => 'superadmin@codebridge.test',
            'password' => Hash::make('Password123!'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        TenantUser::firstOrCreate(
            ['tenant_id' => $this->tenantA->id, 'user_id' => $this->userA->id],
            ['status' => 'active']
        );

        TenantUser::firstOrCreate(
            ['tenant_id' => $this->tenantB->id, 'user_id' => $this->userB->id],
            ['status' => 'active']
        );
    }

    private function makeRequest(string $ip, string $userAgent, ?string $deviceId = null, array $cookies = []): Request
    {
        $server = [
            'REMOTE_ADDR' => $ip,
            'HTTP_USER_AGENT' => $userAgent,
        ];
        if ($deviceId !== null) {
            $server['HTTP_X_DEVICE_ID'] = $deviceId;
        }

        return Request::create('/api/v1/auth/login', 'POST', [], $cookies, [], $server);
    }

    public function test_same_device_same_ip_replaces_previous_active_session_and_revokes_old_token_family(): void
    {
        $service = app(DeviceSessionService::class);
        $ua = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36';
        $req1 = $this->makeRequest('203.0.113.10', $ua, 'device_mac_stable_0001');

        $first = $service->createAuthenticatedSession($this->userA, $this->client, $req1, $this->tenantA->id, ['pos:read'], ['pwd'], false);
        $req2 = $this->makeRequest('203.0.113.10', $ua, 'device_mac_stable_0001');
        $second = $service->createAuthenticatedSession($this->userA, $this->client, $req2, $this->tenantA->id, ['pos:read'], ['pwd'], false);

        $this->assertSame($first['device']->id, $second['device']->id);
        $this->assertNotSame($first['session']->uuid, $second['session']->uuid);

        $first['session']->refresh();
        $this->assertNotNull($first['session']->revoked_at);
        $this->assertSame('superseded_by_new_login', $first['session']->revocation_reason);
        $this->assertNull($first['session']->active_slot_key);

        // Old refresh token family must be revoked
        $this->expectException(\RuntimeException::class);
        RefreshToken::rotate($first['refresh_token']);
    }

    public function test_same_device_different_ip_and_wifi_to_mobile_ipv6_reuses_session_and_logs_history(): void
    {
        $service = app(DeviceSessionService::class);
        $ua = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/131.0.0.0 Mobile Safari/537.36';
        $req = $this->makeRequest('198.51.100.20', $ua, 'device_android_wifi_001');

        $created = $service->createAuthenticatedSession($this->userA, $this->client, $req, $this->tenantA->id, ['pos:read'], ['pwd'], false);
        $session = $created['session'];
        $originalUuid = $session->uuid;

        // 1. Switch to different IPv4 (office Wi-Fi -> cafe Wi-Fi)
        $session->touchLastSeen('198.51.100.77', $ua, force: false);
        $session->refresh();

        $this->assertSame($originalUuid, $session->uuid);
        $this->assertTrue($session->isActive());
        $this->assertSame('198.51.100.20', $session->login_ip);
        $this->assertSame('198.51.100.77', $session->ip_address);
        $this->assertNotNull($session->last_ip_changed_at);

        // 2. Switch Wi-Fi -> Mobile data (IPv6)
        $ipv6 = '2001:db8:85a3::8a2e:370:7334';
        $session->touchLastSeen($ipv6, $ua, force: false);
        $session->refresh();

        $this->assertTrue($session->isActive());
        $this->assertSame('198.51.100.20', $session->login_ip);
        $this->assertSame($ipv6, $session->ip_address);

        $histories = SessionIpHistory::where('user_session_id', $session->id)->orderBy('id')->get();
        $this->assertCount(3, $histories);
        $this->assertSame(['198.51.100.20', '198.51.100.77', $ipv6], $histories->pluck('ip_address')->all());
        $this->assertSame(['login', 'ip_changed', 'ip_changed'], $histories->pluck('event_type')->all());
    }

    public function test_different_devices_sharing_same_ip_remain_separate_active_sessions(): void
    {
        $service = app(DeviceSessionService::class);
        $macUa = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/131.0.0.0 Safari/537.36';
        $winUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0 Safari/537.36';

        $mac = $service->createAuthenticatedSession(
            $this->userA,
            $this->client,
            $this->makeRequest('203.0.113.50', $macUa, 'device_office_mac_0001'),
            $this->tenantA->id,
            ['pos:read'],
            ['pwd'],
            false
        );
        $win = $service->createAuthenticatedSession(
            $this->userA,
            $this->client,
            $this->makeRequest('203.0.113.50', $winUa, 'device_office_win_0002'),
            $this->tenantA->id,
            ['pos:read'],
            ['pwd'],
            false
        );

        $this->assertNotSame($mac['device']->id, $win['device']->id);
        $this->assertTrue($mac['session']->fresh()->isActive());
        $this->assertTrue($win['session']->fresh()->isActive());
    }

    public function test_different_users_using_same_device_id_remain_isolated(): void
    {
        $service = app(DeviceSessionService::class);
        $ua = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/131.0.0.0 Safari/537.36';

        $a = $service->createAuthenticatedSession(
            $this->userA,
            $this->client,
            $this->makeRequest('203.0.113.88', $ua, 'shared_kiosk_device_01'),
            $this->tenantA->id,
            ['pos:read'],
            ['pwd'],
            false
        );
        $b = $service->createAuthenticatedSession(
            $this->userB,
            $this->client,
            $this->makeRequest('203.0.113.88', $ua, 'shared_kiosk_device_01'),
            $this->tenantB->id,
            ['pos:read'],
            ['pwd'],
            false
        );

        $this->assertNotSame($a['device']->id, $b['device']->id);
        $this->assertSame($this->userA->id, $a['device']->user_id);
        $this->assertSame($this->userB->id, $b['device']->user_id);
        $this->assertTrue($a['session']->fresh()->isActive());
        $this->assertTrue($b['session']->fresh()->isActive());
    }

    public function test_android_and_macos_user_agents_never_share_same_device_record(): void
    {
        $service = app(DeviceSessionService::class);
        $macUa = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36';
        $androidUa = 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 Chrome/131.0.0.0 Mobile Safari/537.36';

        // Both send the exact same client-supplied X-Device-Id
        $mac = $service->createAuthenticatedSession(
            $this->userA,
            $this->client,
            $this->makeRequest('203.0.113.11', $macUa, 'copied_device_id_9999'),
            $this->tenantA->id,
            ['pos:read'],
            ['pwd'],
            false
        );

        $android = $service->createAuthenticatedSession(
            $this->userA,
            $this->client,
            $this->makeRequest('203.0.113.12', $androidUa, 'copied_device_id_9999'),
            $this->tenantA->id,
            ['pos:read'],
            ['pwd'],
            false
        );

        $this->assertNotSame($mac['device']->id, $android['device']->id);
        $this->assertNotSame($mac['device']->uuid, $android['device']->uuid);
        $this->assertSame('macos', $mac['device']->fresh()->os_family);
        $this->assertSame('android', $android['device']->fresh()->os_family);
        $this->assertTrue($mac['session']->fresh()->isActive());
        $this->assertTrue($android['session']->fresh()->isActive());

        $this->assertTrue(
            SecurityEvent::where('event_type', 'device_os_mismatch_separated')
                ->where('user_id', $this->userA->id)
                ->exists()
        );
    }

    public function test_refresh_token_rotation_preserves_session_uuid_increments_counter_and_detects_reuse(): void
    {
        $service = app(DeviceSessionService::class);
        $ua = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/131.0.0.0 Safari/537.36';
        $created = $service->createAuthenticatedSession(
            $this->userA,
            $this->client,
            $this->makeRequest('203.0.113.30', $ua, 'device_rotate_test_001'),
            $this->tenantA->id,
            ['pos:read'],
            ['pwd'],
            false
        );

        $originalUuid = $created['session']->uuid;
        $rot1 = RefreshToken::rotate($created['refresh_token']);
        $rot2 = RefreshToken::rotate($rot1['credential']);

        $this->assertSame($originalUuid, $rot2['session']->uuid);
        $this->assertSame(2, (int) $rot2['session']->fresh()->token_rotation_count);
        $this->assertSame(
            1,
            UserSession::where('user_id', $this->userA->id)->whereNull('revoked_at')->count()
        );

        // Replay old consumed refresh token -> revokes entire session family & clears active_slot_key
        try {
            RefreshToken::rotate($created['refresh_token']);
            $this->fail('Expected replay exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already consumed', $e->getMessage());
        }

        $session = $created['session']->fresh();
        $this->assertNotNull($session->revoked_at);
        $this->assertSame('replay_attack_detected', $session->revocation_reason);
        $this->assertNull($session->active_slot_key);
    }

    public function test_concurrent_logins_produce_only_one_active_session_for_same_device_and_app(): void
    {
        $service = app(DeviceSessionService::class);
        $ua = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/131.0.0.0 Safari/537.36';

        for ($i = 0; $i < 5; $i++) {
            $service->createAuthenticatedSession(
                $this->userA,
                $this->client,
                $this->makeRequest('203.0.113.40', $ua, 'device_concurrent_0001'),
                $this->tenantA->id,
                ['pos:read'],
                ['pwd'],
                false
            );
        }

        $activeCount = UserSession::where('user_id', $this->userA->id)
            ->where('api_client_id', $this->client->id)
            ->whereNull('revoked_at')
            ->count();

        $totalCount = UserSession::where('user_id', $this->userA->id)
            ->where('api_client_id', $this->client->id)
            ->count();

        $this->assertSame(1, $activeCount);
        $this->assertSame(5, $totalCount);
    }

    public function test_expired_and_revoked_sessions_cannot_rotate_refresh_tokens(): void
    {
        $service = app(DeviceSessionService::class);
        $ua = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/131.0.0.0 Safari/537.36';

        $expired = $service->createAuthenticatedSession(
            $this->userA,
            $this->client,
            $this->makeRequest('203.0.113.60', $ua, 'device_expired_test_01'),
            $this->tenantA->id,
            ['pos:read'],
            ['pwd'],
            false
        );
        $expired['session']->update(['expires_at' => Carbon::now()->subMinute()]);

        try {
            RefreshToken::rotate($expired['refresh_token']);
            $this->fail('Expected expired session exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('expired', strtolower($e->getMessage()));
        }

        $revoked = $service->createAuthenticatedSession(
            $this->userA,
            $this->client,
            $this->makeRequest('203.0.113.61', $ua, 'device_revoked_test_02'),
            $this->tenantA->id,
            ['pos:read'],
            ['pwd'],
            false
        );
        $revoked['session']->revoke('admin_forced_logout');

        try {
            RefreshToken::rotate($revoked['refresh_token']);
            $this->fail('Expected revoked session exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('revoked', strtolower($e->getMessage()));
        }
    }

    public function test_spoofed_forwarded_ip_headers_from_untrusted_peer_are_ignored(): void
    {
        // Configure trusted proxies strictly to private RFC1918 + loopback
        Request::setTrustedProxies(
            ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.1', '::1'],
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO
        );

        // Untrusted public attacker spoofing X-Forwarded-For and CF-Connecting-IP
        $spoofed = Request::create('/api/v1/auth/me', 'GET', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.99',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
            'HTTP_CF_CONNECTING_IP' => '5.6.7.8',
        ]);
        $this->assertSame('198.51.100.99', ClientIpResolver::resolve($spoofed));

        // Trusted Nginx/Cloudflare proxy forwarding genuine client IP
        $trusted = Request::create('/api/v1/auth/me', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.77',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.77',
        ]);
        $this->assertSame('203.0.113.77', ClientIpResolver::resolve($trusted));
    }

    public function test_super_admin_session_api_and_cross_tenant_isolation(): void
    {
        $service = app(DeviceSessionService::class);
        $ua = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/131.0.0.0 Safari/537.36';

        $sessionB = $service->createAuthenticatedSession(
            $this->userB,
            $this->client,
            $this->makeRequest('203.0.113.200', $ua, 'device_tenant_b_00001'),
            $this->tenantB->id,
            ['pos:read'],
            ['pwd'],
            false
        )['session'];

        $sessionB->touchLastSeen('203.0.113.201', $ua, force: false);

        // Tenant A admin must NOT access Tenant B's session or IP history
        $this->actingAs($this->userA, 'sanctum')
            ->withHeaders(['X-App-Key' => $this->client->client_key])
            ->getJson("/api/v1/user-sessions/{$sessionB->uuid}")
            ->assertStatus(404);

        $this->actingAs($this->userA, 'sanctum')
            ->withHeaders(['X-App-Key' => $this->client->client_key])
            ->getJson("/api/v1/user-sessions/{$sessionB->uuid}/ip-history")
            ->assertStatus(404);

        // Super Admin receives full session fields + paginated IP history
        $showRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->withHeaders(['X-App-Key' => $this->client->client_key])
            ->getJson("/api/v1/user-sessions/{$sessionB->uuid}")
            ->assertOk();

        $showRes->assertJsonPath('data.session_uuid', $sessionB->uuid)
            ->assertJsonPath('data.login_ip_address', '203.0.113.200')
            ->assertJsonPath('data.last_ip_address', '203.0.113.201')
            ->assertJsonPath('data.os_family', 'macos')
            ->assertJsonPath('data.tenant_name', 'Tenant Beta')
            ->assertJsonPath('data.user_email', 'bob@beta.test')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.token_rotation_count', 0);

        $historyRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->withHeaders(['X-App-Key' => $this->client->client_key])
            ->getJson("/api/v1/user-sessions/{$sessionB->uuid}/ip-history")
            ->assertOk();

        $historyRes->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.login_ip_address', '203.0.113.200')
            ->assertJsonPath('meta.last_ip_address', '203.0.113.201');
    }
}

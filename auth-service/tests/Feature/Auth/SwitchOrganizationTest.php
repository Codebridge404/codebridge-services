<?php

namespace Tests\Feature\Auth;

use App\Models\Auth\User;
use App\Models\Organization\Tenant;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SwitchOrganizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_switch_organization_persists_across_refresh_and_organizations_endpoint(): void
    {
        $tenantA = Tenant::create(['name' => 'Alpha Cafe', 'slug' => 'alpha-cafe', 'status' => 'active']);
        $tenantB = Tenant::create(['name' => 'Beta Bakery', 'slug' => 'beta-bakery', 'status' => 'active']);
        $tenantC = Tenant::create(['name' => 'Gamma Forbidden', 'slug' => 'gamma-forbidden', 'status' => 'active']);

        $user = User::factory()->create([
            'password' => Hash::make('Password123!'),
            'is_active' => true,
        ]);

        DB::table('tenant_users')->insert([
            [
                'tenant_id' => $tenantA->id,
                'user_id' => $user->id,
                'status' => 'active',
                'joined_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $tenantB->id,
                'user_id' => $user->id,
                'status' => 'active',
                'joined_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // 1. Login -> defaults to first active membership (Org A)
        $loginRes = $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
            'X-Device-Id' => 'switch-org-device-11112222',
        ])->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertOk();

        $tokenA = $loginRes->json('access_token');

        // 2. Non-member org switch is forbidden (403)
        $this->withToken($tokenA)
            ->postJson('/api/v1/auth/switch-organization', ['tenant_id' => $tenantC->id])
            ->assertStatus(403);

        // 3. Switch to Org B
        $switchRes = $this->withToken($tokenA)
            ->withHeader('X-Device-Id', 'switch-org-device-11112222')
            ->postJson('/api/v1/auth/switch-organization', ['tenant_id' => $tenantB->id])
            ->assertOk();

        $tokenB = $switchRes->json('access_token');
        $refreshB = $switchRes->json('refresh_token');
        $this->assertEquals($tenantB->id, $switchRes->json('user.tenant_id'));
        $this->assertEquals('Beta Bakery', $switchRes->json('user.tenant_name'));

        $claimsB = app(JwtService::class)->verify($tokenB);
        $this->assertEquals($tenantB->id, (int) $claimsB['tenant_id']);

        // 4. Simulate page reload -> POST /api/v1/auth/refresh MUST keep Org B (not snap back to Org A!)
        $refreshRes = $this->withHeader('X-Device-Id', 'switch-org-device-11112222')
            ->postJson('/api/v1/auth/refresh', ['refresh_token' => $refreshB])
            ->assertOk();

        $refreshedToken = $refreshRes->json('access_token');
        $this->assertEquals($tenantB->id, $refreshRes->json('user.tenant_id'));
        $this->assertEquals('Beta Bakery', $refreshRes->json('user.tenant_name'));

        $refreshedClaims = app(JwtService::class)->verify($refreshedToken);
        $this->assertEquals($tenantB->id, (int) $refreshedClaims['tenant_id']);

        // 5. GET /api/v1/auth/organizations and /api/v1/me MUST reflect Org B as active
        $orgsRes = $this->withToken($refreshedToken)
            ->getJson('/api/v1/auth/organizations')
            ->assertOk();

        $this->assertEquals($tenantB->id, $orgsRes->json('active_tenant_id'));
        $orgB = collect($orgsRes->json('data'))->firstWhere('id', $tenantB->id);
        $orgA = collect($orgsRes->json('data'))->firstWhere('id', $tenantA->id);
        $this->assertTrue($orgB['is_active']);
        $this->assertFalse($orgA['is_active']);

        $meRes = $this->withToken($refreshedToken)
            ->getJson('/api/v1/me')
            ->assertOk();
        $this->assertEquals($tenantB->id, $meRes->json('user.tenant_id'));
        $this->assertEquals('Beta Bakery', $meRes->json('user.tenant_name'));
    }
}

<?php

namespace Tests\Feature\Auth;

use App\Models\Auth\User;
use App\Models\Organization\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SuspendedTenantEnforcementTest extends TestCase
{
    use RefreshDatabase;

    public function test_suspended_tenant_blocks_login_refresh_and_revokes_all_active_sessions(): void
    {
        $tenant = Tenant::create(['name' => 'Suspended Coffee', 'slug' => 'suspended-coffee', 'status' => 'active']);

        $superAdmin = User::factory()->create([
            'password' => Hash::make('Password123!'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);
        $superRoleId = DB::table('roles')->insertGetId([
            'name' => 'Super Admin',
            'slug' => 'super_admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_roles')->insert([
            'user_id' => $superAdmin->id,
            'role_id' => $superRoleId,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $owner = User::factory()->create([
            'password' => Hash::make('Password123!'),
            'is_active' => true,
        ]);
        DB::table('tenant_users')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'status' => 'active',
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Owner logs in while tenant is active
        $loginRes = $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
            'X-Device-Id' => 'suspend-test-device-11112222',
        ])->postJson('/api/v1/auth/login', [
            'email' => $owner->email,
            'password' => 'Password123!',
        ])->assertOk();

        $ownerToken = $loginRes->json('access_token');
        $ownerRefresh = $loginRes->json('refresh_token');

        $this->withToken($ownerToken)->getJson('/api/v1/me')->assertOk();

        // 2. Super Admin suspends the tenant -> all tenant sessions immediately revoked
        $adminLogin = $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
            'X-Device-Id' => 'super-admin-device-11112222',
        ])->postJson('/api/v1/auth/login', [
            'email' => $superAdmin->email,
            'password' => 'Password123!',
        ])->assertOk();

        $adminToken = $adminLogin->json('access_token');

        $suspendRes = $this->withToken($adminToken)
            ->postJson("/api/v1/super-admin/tenants/{$tenant->id}/suspend")
            ->assertOk();

        $this->assertEquals('suspended', $suspendRes->json('status'));

        // 3. Existing logged-in owner session is immediately blocked with 403 TENANT_SUSPENDED on /api/v1/me and /api/v1/auth/refresh
        $this->withToken($ownerToken)
            ->getJson('/api/v1/me')
            ->assertStatus(403)
            ->assertJsonPath('code', 'TENANT_SUSPENDED');

        $this->withoutHeader('Authorization')
            ->postJson('/api/v1/auth/refresh', ['refresh_token' => $ownerRefresh])
            ->assertStatus(403)
            ->assertJsonPath('code', 'TENANT_SUSPENDED');

        // 4. Owner cannot log in while tenant is suspended
        $this->withoutHeader('Authorization')->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
            'X-Device-Id' => 'suspend-test-device-11112222',
        ])->postJson('/api/v1/auth/login', [
            'email' => $owner->email,
            'password' => 'Password123!',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'TENANT_SUSPENDED');

        // 5. Super Admin reactivates tenant -> owner can log in again
        $this->withToken($adminToken)
            ->postJson("/api/v1/super-admin/tenants/{$tenant->id}/suspend")
            ->assertOk()
            ->assertJsonPath('status', 'active');

        $this->withoutHeader('Authorization')->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
            'X-Device-Id' => 'suspend-test-device-11112222',
        ])->postJson('/api/v1/auth/login', [
            'email' => $owner->email,
            'password' => 'Password123!',
        ])->assertOk();
    }
}

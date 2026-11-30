<?php

namespace Tests\Feature;

use App\Models\Auth\User;
use App\Models\Organization\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test regular user cannot access super-admin endpoints.
     */
    public function test_regular_user_cannot_access_super_admin(): void
    {
        $user = User::factory()->create([
            'role' => 'user',
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/v1/super-admin/tenants')->assertStatus(403);
    }

    /**
     * Test super_admin can view tenants and telemetry.
     */
    public function test_super_admin_can_access_dashboard_and_tenants(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
        ]);

        Sanctum::actingAs($superAdmin, ['*']);

        $this->getJson('/api/v1/super-admin/tenants')->assertStatus(200);
        $this->getJson('/api/v1/super-admin/subscription-plans')->assertStatus(200);
        $this->getJson('/api/v1/super-admin/infrastructure/telemetry')->assertStatus(200);
    }

    /**
     * Test super_admin can list tenants when tenants have NULL owner_user_id (regression test).
     */
    public function test_super_admin_can_list_tenants_with_null_owner_and_unassigned_relations(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
        ]);

        // Insert tenant with NULL owner_user_id (simulates newly created or unlinked tenant)
        DB::table('tenants')->insert([
            'name' => 'Standalone Tenant Without Owner',
            'slug' => 'standalone-no-owner',
            'client_tier' => 'business_runner',
            'status' => 'active',
            'owner_user_id' => null,
            'email' => 'unlinked@standalone.dev',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($superAdmin, ['*']);

        $response = $this->getJson('/api/v1/super-admin/tenants');
        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    '*' => [
                        'id',
                        'name',
                        'slug',
                        'client_tier',
                        'status',
                        'enabled_modules',
                        'payment_settings',
                        'outlets_count',
                        'users_count',
                        'owner',
                        'subscription',
                        'subscriptions',
                        'created_at',
                        'updated_at',
                    ],
                ],
                'stats' => [
                    'total',
                    'active',
                    'trial',
                    'suspended',
                    'enterprise_org',
                    'business_runner',
                    'free_personal',
                ],
            ]);

        $this->assertTrue($response->json('success'));
        $this->assertCount(1, $response->json('data'));
        $this->assertNull($response->json('data.0.owner'));
        $this->assertIsArray($response->json('data.0.subscriptions'));
        $this->assertEquals(1, $response->json('stats.total'));
    }

    public function test_super_admin_can_crud_tenant_by_uuid_and_id(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $tenant = Tenant::create([
            'name' => 'UUID Org',
            'slug' => 'uuid-org-crud',
            'uuid' => '550e8400-e29b-41d4-a716-446655440099',
            'status' => 'active',
        ]);

        Sanctum::actingAs($superAdmin, ['*']);

        // Show by UUID
        $this->getJson("/api/v1/super-admin/tenants/{$tenant->uuid}")
            ->assertOk()
            ->assertJsonPath('data.name', 'UUID Org');

        // Update by UUID (PUT)
        $this->putJson("/api/v1/super-admin/tenants/{$tenant->uuid}", [
            'name' => 'UUID Org Updated',
        ])->assertOk()
            ->assertJsonPath('data.name', 'UUID Org Updated');

        // Update by UUID (PATCH)
        $this->patchJson("/api/v1/super-admin/tenants/{$tenant->uuid}", [
            'name' => 'UUID Org Patched',
        ])->assertOk()
            ->assertJsonPath('data.name', 'UUID Org Patched');

        // Suspend by UUID
        $this->postJson("/api/v1/super-admin/tenants/{$tenant->uuid}/suspend")
            ->assertOk()
            ->assertJsonPath('status', 'suspended');

        // Ensure restrictOnDelete children (notification_providers, user_sessions, refresh_tokens) do not block deletion
        $member = User::factory()->create(['tenant_id' => $tenant->id]);
        $clientId = DB::table('api_clients')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Test Client',
            'client_key' => hash('sha256', 'test-client-key'),
            'client_type' => 'first_party',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sessionId = DB::table('user_sessions')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'user_id' => $member->id,
            'tenant_id' => $tenant->id,
            'api_client_id' => $clientId,
            'permissions' => '[]',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $rootTokenId = DB::table('refresh_tokens')->insertGetId([
            'session_id' => $sessionId,
            'token_id' => Str::random(32),
            'token_hash' => hash('sha256', 'root-token'),
            'expires_at' => now()->addDay(),
        ]);
        DB::table('refresh_tokens')->insert([
            'session_id' => $sessionId,
            'parent_token_id' => $rootTokenId,
            'token_id' => Str::random(32),
            'token_hash' => hash('sha256', 'child-token'),
            'expires_at' => now()->addDay(),
        ]);
        DB::table('notification_providers')->insert([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'channel' => 'telegram',
            'provider' => 'telegram',
            'environment' => 'sandbox',
            'name' => 'Tenant Telegram',
            'credentials' => 'encrypted-placeholder',
            'settings' => '{}',
            'is_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Delete by UUID
        $this->deleteJson("/api/v1/super-admin/tenants/{$tenant->uuid}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('tenants', ['id' => $tenant->id]);
    }
}

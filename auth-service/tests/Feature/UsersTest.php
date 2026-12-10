<?php

namespace Tests\Feature;

use App\Models\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UsersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test unauthenticated access to users is blocked.
     */
    public function test_unauthenticated_user_access_is_blocked(): void
    {
        $this->getJson('/api/v1/users')->assertStatus(401);
        $this->getJson('/api/v1/users/lookup')->assertStatus(401);
    }

    /**
     * Test admin can access users directory and lookup.
     */
    public function test_admin_can_access_users_list_and_lookup(): void
    {
        $admin = User::factory()->inWorkspace()->create([
            'role' => 'admin',
        ]);

        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/v1/users')->assertStatus(200);
        $this->getJson('/api/v1/users/lookup')->assertStatus(200);
    }

    /**
     * Test inviting staff enforces role and outlet belonging to the invited tenant.
     */
    public function test_inviting_staff_enforces_tenant_ownership_for_role_and_outlet(): void
    {
        $admin = User::factory()->inWorkspace()->create([
            'role' => 'admin',
        ]);
        $tenantId = $admin->tenant_id;

        // Create tenant-owned outlet
        $outletUuid = (string) Str::uuid();
        DB::table('outlets')->insert([
            'uuid' => $outletUuid,
            'tenant_id' => $tenantId,
            'name' => 'Branch 1',
            'code' => 'BR-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Create other tenant and outlet
        $otherTenantId = DB::table('tenants')->insertGetId([
            'name' => 'Other Tenant',
            'slug' => 'other-tenant-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherOutletUuid = (string) Str::uuid();
        DB::table('outlets')->insert([
            'uuid' => $otherOutletUuid,
            'tenant_id' => $otherTenantId,
            'name' => 'Foreign Branch',
            'code' => 'FOR-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Create tenant-owned role
        $roleId = DB::table('roles')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Barista',
            'slug' => 'barista-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Create role belonging to another tenant
        $otherRoleId = DB::table('roles')->insertGetId([
            'tenant_id' => $otherTenantId,
            'name' => 'Foreign Role',
            'slug' => 'foreign-role-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($admin, ['*']);

        // 1. Foreign role must be rejected
        $this->postJson('/api/v1/users/invite', [
            'email' => 'new.staff@example.com',
            'role_id' => $otherRoleId,
        ])->assertStatus(422);

        // 2. Foreign outlet must be rejected
        $this->postJson('/api/v1/users/invite', [
            'email' => 'new.staff@example.com',
            'role_id' => $roleId,
            'outlet_uuid' => $otherOutletUuid,
        ])->assertStatus(422);

        // 3. Valid invitation within tenant succeeds
        $res = $this->postJson('/api/v1/users/invite', [
            'email' => 'new.staff@example.com',
            'role_id' => $roleId,
            'outlet_uuid' => $outletUuid,
        ])->assertStatus(201);

        $res->assertJsonPath('data.email', 'new.staff@example.com');
        $res->assertJsonPath('data.role_id', $roleId);
        $res->assertJsonPath('data.outlet_uuid', $outletUuid);

        // Verify stored invitation in user_invitations
        $invitation = DB::table('user_invitations')
            ->where('email', 'new.staff@example.com')
            ->first();
        $this->assertNotNull($invitation);
        $this->assertEquals($tenantId, $invitation->tenant_id);
        $this->assertEquals($roleId, $invitation->role_id);
        $this->assertEquals($outletUuid, $invitation->outlet_uuid);
        $this->assertEquals($admin->id, $invitation->invited_by);
        $this->assertNotNull($invitation->token_hash);
    }

    public function test_deleting_user_with_security_events_nullifies_user_id_and_deletes_user(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Delete User Tenant',
            'slug' => 'delete-user-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $admin = User::factory()->create([
            'tenant_id' => $tenantId,
            'role' => 'organization',
        ]);
        $target = User::factory()->create([
            'tenant_id' => $tenantId,
            'role' => 'cashier',
        ]);

        DB::table('security_events')->insert([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'user_id' => $target->id,
            'request_id' => (string) Str::uuid(),
            'event_type' => 'login_failed',
            'severity' => 'low',
            'rule_code' => 'AUTH_FAILED',
            'summary' => 'Failed login test',
            'occurred_at' => now(),
            'created_at' => now(),
        ]);

        Sanctum::actingAs($admin, ['*']);

        $this->deleteJson("/api/v1/users/{$target->id}")
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertDatabaseMissing('users', ['id' => $target->id]);
        $this->assertDatabaseHas('security_events', [
            'tenant_id' => $tenantId,
            'user_id' => null,
            'event_type' => 'login_failed',
        ]);
    }
}

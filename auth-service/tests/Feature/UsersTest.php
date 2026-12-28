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

    public function test_lookup_and_attach_enforce_tenant_isolation_and_invitation_consent(): void
    {
        $tenantAId = DB::table('tenants')->insertGetId([
            'name' => 'Tenant Alpha',
            'slug' => 'tenant-alpha-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $tenantBId = DB::table('tenants')->insertGetId([
            'name' => 'Tenant Beta',
            'slug' => 'tenant-beta-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $adminA = User::factory()->create([
            'tenant_id' => $tenantAId,
            'role' => 'organization',
            'name' => 'Alpha Admin',
            'email' => 'alpha.admin@example.com',
        ]);
        $userB = User::factory()->create([
            'tenant_id' => $tenantBId,
            'role' => 'cashier',
            'name' => 'Beta Target',
            'email' => 'beta.target@example.com',
        ]);
        $superAdmin = User::factory()->create([
            'tenant_id' => null,
            'role' => 'super_admin',
            'name' => 'Platform SA',
            'email' => 'platform.sa.lookup@example.com',
        ]);

        // 1. Tenant A admin lookup must NOT enumerate Tenant B user PII or tenant_name
        Sanctum::actingAs($adminA, ['*']);
        $lookupA = $this->getJson('/api/v1/users/lookup?q=beta.target')->assertOk();
        $this->assertCount(0, $lookupA->json('data'));

        // Platform super_admin CAN still look up across tenants
        Sanctum::actingAs($superAdmin, ['*']);
        $lookupSa = $this->getJson('/api/v1/users/lookup?q=beta.target')->assertOk();
        $this->assertCount(1, $lookupSa->json('data'));

        // 2. Tenant A admin cannot silently attach Tenant B user without accepted invitation
        Sanctum::actingAs($adminA, ['*']);
        $this->postJson('/api/v1/users/attach', [
            'user_id' => $userB->id,
            'role' => 'cashier',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'INVITATION_CONSENT_REQUIRED');

        $this->assertDatabaseMissing('tenant_users', [
            'tenant_id' => $tenantAId,
            'user_id' => $userB->id,
        ]);

        // 3. Once user accepts an invitation for Tenant A, attach succeeds
        DB::table('user_invitations')->insert([
            'tenant_id' => $tenantAId,
            'email' => $userB->email,
            'invited_by' => $adminA->id,
            'role_id' => DB::table('roles')->insertGetId([
                'tenant_id' => $tenantAId,
                'name' => 'Cashier',
                'slug' => 'cashier',
                'created_at' => now(),
                'updated_at' => now(),
            ]),
            'token_hash' => hash('sha256', 'accepted-token-'.uniqid()),
            'accepted_at' => now(),
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/users/attach', [
            'user_id' => $userB->id,
            'role' => 'cashier',
        ])->assertOk();

        $this->assertDatabaseHas('tenant_users', [
            'tenant_id' => $tenantAId,
            'user_id' => $userB->id,
        ]);
    }

    /**
     * Test user listing, lookup, and admin user endpoints return accurate verification, 2FA, language, and timestamp fields.
     */
    public function test_user_listings_return_verification_two_factor_language_and_updated_at(): void
    {
        $admin = User::factory()->inWorkspace()->create([
            'role' => 'admin',
            'email_verified_at' => now(),
            'two_factor_enabled' => true,
            'preferred_language' => 'km',
            'email' => 'directory.admin@example.com',
        ]);

        Sanctum::actingAs($admin, ['*']);

        $endpoints = [
            '/api/v1/users',
            '/api/v1/users/lookup?q='.urlencode($admin->email),
            '/api/v1/admin/users',
        ];

        foreach ($endpoints as $endpoint) {
            $response = $this->getJson($endpoint)->assertOk();
            $matched = collect($response->json('data'))->firstWhere('id', $admin->id);

            $this->assertNotNull($matched, "Expected admin user in {$endpoint} response.");
            $this->assertSame('admin', $matched['role'], $endpoint);
            $this->assertSame('Admin', $matched['role_name'], $endpoint);
            $this->assertNotNull($matched['email_verified_at'], "email_verified_at missing in {$endpoint}");
            $this->assertTrue($matched['is_email_verified'], "is_email_verified should be true in {$endpoint}");
            $this->assertTrue($matched['two_factor_enabled'], "two_factor_enabled should be true in {$endpoint}");
            $this->assertSame('km', $matched['preferred_language'], "preferred_language mismatch in {$endpoint}");
            $this->assertNotNull($matched['updated_at'], "updated_at missing in {$endpoint}");
        }
    }

    public function test_directories_only_show_the_managers_active_outlet(): void
    {
        $admin = User::factory()->inWorkspace()->create(['role' => 'admin']);
        $tenantId = $admin->tenant_id;
        $main = (string) Str::uuid();
        $other = (string) Str::uuid();
        foreach ([$main, $other] as $uuid) {
            DB::table('outlets')->insert([
                'tenant_id' => $tenantId, 'uuid' => $uuid, 'name' => 'Branch', 'code' => $uuid,
            ]);
        }

        $manager = User::factory()->create(['tenant_id' => $tenantId, 'role' => 'outlet_manager', 'outlet_uuid' => $main]);
        $staff = User::factory()->create([
            'tenant_id' => $tenantId, 'role' => 'cashier', 'outlet_uuid' => $main, 'email' => 'staff.main@example.com',
        ]);
        $otherStaff = User::factory()->create([
            'tenant_id' => $tenantId, 'role' => 'cashier', 'outlet_uuid' => $other, 'email' => 'staff.other@example.com',
        ]);
        DB::table('tenant_user_outlets')->insert([
            'tenant_user_id' => DB::table('tenant_users')->where('user_id', $otherStaff->id)->value('id'),
            'outlet_uuid' => $main, 'is_active' => false,
        ]);

        Sanctum::actingAs($manager, ['*']);
        $paths = ['/api/v1/users', '/api/v1/users/lookup', '/api/v1/admin/users'];
        foreach ($paths as $path) {
            $this->getJson($path.'?q=staff.')->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $staff->id);
        }

        DB::table('tenant_user_outlets')
            ->where('tenant_user_id', DB::table('tenant_users')->where('user_id', $manager->id)->value('id'))
            ->update(['is_active' => false]);
        foreach ($paths as $path) {
            $this->getJson($path.'?q=staff.')->assertForbidden();
        }

        Sanctum::actingAs($admin, ['*']);
        foreach ($paths as $path) {
            $this->getJson($path.'?q=staff.')->assertOk()->assertJsonCount(2, 'data');
        }
    }

    public function test_switched_platform_directory_honors_target_and_excludes_former_members(): void
    {
        $platform = User::factory()->create(['role' => 'super_admin']);
        $member = User::factory()->inWorkspace()->create(['role' => 'cashier', 'email' => 'team.member@example.com']);
        User::factory()->inWorkspace()->create(['role' => 'admin', 'email' => 'team.other@example.com']);
        $former = User::factory()->create(['tenant_id' => $member->tenant_id, 'email' => 'team.former@example.com']);
        DB::table('tenant_users')->where('user_id', $former->id)->update(['status' => 'left', 'left_at' => now()]);

        Sanctum::actingAs($platform, ['*']);
        $this->withHeader('X-Target-Tenant-ID', (string) $member->tenant_id);
        foreach (['/api/v1/users', '/api/v1/users/lookup', '/api/v1/admin/users'] as $path) {
            $this->getJson($path.'?q=team.')->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $member->id);
        }
    }

    public function test_directory_pages_are_stable_and_query_count_does_not_grow_per_user(): void
    {
        $admin = User::factory()->inWorkspace()->create(['role' => 'admin']);
        $this->freezeTime();
        User::factory()->count(12)->create([
            'name' => 'Directory Staff', 'tenant_id' => $admin->tenant_id, 'role' => 'cashier',
        ]);
        Sanctum::actingAs($admin, ['*']);
        foreach (['/api/v1/users', '/api/v1/admin/users'] as $path) {
            $url = $path.'?q=Directory%20Staff&per_page=';
            $first = $this->getJson($url.'6&page=1')->assertOk()->assertJsonPath('pagination.total', 12);
            $second = $this->getJson($url.'6&page=2')->assertOk();
            $ids = array_merge($first->json('data.*.id'), $second->json('data.*.id'));
            $this->assertCount(12, array_unique($ids));

            DB::enableQueryLog();
            try {
                DB::flushQueryLog();
                $this->getJson($url.'1')->assertOk()->assertJsonCount(1, 'data');
                $single = count(DB::getQueryLog());
                DB::flushQueryLog();
                $this->getJson($url.'12')->assertOk()->assertJsonCount(12, 'data');
                $this->assertLessThanOrEqual($single, count(DB::getQueryLog()), $path);
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }
        $this->getJson('/api/v1/users/lookup?q=Directory%20Staff')->assertOk()->assertJsonCount(10, 'data');
    }
}

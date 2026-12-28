<?php

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use App\Services\UserAuthorizationService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RbacRolesHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    private function createTenant(string $name, string $slug): int
    {
        return DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'slug' => $slug,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createTenantUser(int $tenantId, string $roleSlug): User
    {
        return User::factory()->inWorkspace()->create([
            'role' => $roleSlug,
            'tenant_id' => $tenantId,
            'is_active' => true,
        ]);
    }

    public function test_rbac_01_admin_roles_hides_foreign_tenant_roles_from_outlet_manager_and_supervisor(): void
    {
        $tenantA = $this->createTenant('Tenant A', 'tenant-a-rbac');
        $tenantB = $this->createTenant('Tenant B', 'tenant-b-rbac');

        // Tenant B custom roles whose slugs match allowedStaff ('cashier' & 'employee')
        $foreignCashierRoleId = DB::table('roles')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantB,
            'company_id' => $tenantB,
            'name' => 'Tenant B Special Cashier',
            'slug' => 'cashier',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Tenant A own matching custom role
        $ownEmployeeRoleId = DB::table('roles')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantA,
            'company_id' => $tenantA,
            'name' => 'Tenant A Floor Employee',
            'slug' => 'employee',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['outlet_manager', 'supervisor'] as $roleSlug) {
            $caller = $this->createTenantUser($tenantA, $roleSlug);
            Sanctum::actingAs($caller, ['*']);

            $res = $this->getJson('/api/v1/admin/roles')->assertOk();
            $returnedIds = collect($res->json('data'))->pluck('id')->all();

            $this->assertNotContains($foreignCashierRoleId, $returnedIds, "{$roleSlug} must not see Tenant B role");
            $this->assertContains($ownEmployeeRoleId, $returnedIds, "{$roleSlug} should see Tenant A matching role");
        }

        // Platform super admin still sees all roles
        $superAdmin = User::factory()->inWorkspace()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        Sanctum::actingAs($superAdmin, ['*']);

        $superRes = $this->getJson('/api/v1/admin/roles')->assertOk();
        $superIds = collect($superRes->json('data'))->pluck('id')->all();
        $this->assertContains($foreignCashierRoleId, $superIds);
        $this->assertContains($ownEmployeeRoleId, $superIds);
    }

    public function test_rbac_02_create_and_update_role_accept_numeric_and_string_permission_ids(): void
    {
        $tenantId = $this->createTenant('Role Create Org', 'role-create-org');
        $admin = $this->createTenantUser($tenantId, 'organization');
        Sanctum::actingAs($admin, ['*']);

        $permIds = DB::table('permissions')
            ->whereRaw("LOWER(slug) NOT LIKE 'platform.%'")
            ->orderBy('id')
            ->limit(2)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->assertCount(2, $permIds);

        // Numeric permission IDs on create
        $createRes = $this->postJson('/api/v1/roles', [
            'name' => 'Senior Cashier',
            'description' => 'Custom cashier role with numeric permission IDs',
            'permission_ids' => $permIds,
        ])->assertStatus(201);

        $roleId = (int) $createRes->json('data.id');
        $storedIds = DB::table('role_permissions')
            ->where('role_id', $roleId)
            ->pluck('permission_id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();
        $this->assertSame($permIds, $storedIds);

        // Update with single numeric ID, then clear permissions
        $this->putJson("/api/v1/roles/{$roleId}", [
            'name' => 'Senior Cashier Updated',
            'permission_ids' => [$permIds[0]],
        ])->assertOk();
        $this->assertSame(1, DB::table('role_permissions')->where('role_id', $roleId)->count());

        $this->putJson("/api/v1/roles/{$roleId}", [
            'permission_ids' => [],
        ])->assertOk();
        $this->assertSame(0, DB::table('role_permissions')->where('role_id', $roleId)->count());

        // Create role without permissions
        $this->postJson('/api/v1/roles', [
            'name' => 'Observer Role',
        ])->assertStatus(201);
    }

    public function test_rbac_03_nonexistent_or_invalid_permission_ids_return_422_instead_of_500(): void
    {
        $tenantId = $this->createTenant('Invalid Perm Org', 'invalid-perm-org');
        $admin = $this->createTenantUser($tenantId, 'organization');
        Sanctum::actingAs($admin, ['*']);

        $validPermId = (int) DB::table('permissions')
            ->whereRaw("LOWER(slug) NOT LIKE 'platform.%'")
            ->value('id');

        // Create with nonexistent permission ID -> 422
        $this->postJson('/api/v1/roles', [
            'name' => 'Broken Role',
            'permission_ids' => [999999],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['permission_ids.0']);

        // Create with non-integer permission ID -> 422
        $this->postJson('/api/v1/roles', [
            'name' => 'Malformed Role',
            'permission_ids' => ['not-a-valid-id'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['permission_ids.0']);

        // Create valid role first, then attempt update with nonexistent permission ID -> 422 and preserve existing
        $createRes = $this->postJson('/api/v1/roles', [
            'name' => 'Stable Role',
            'permission_ids' => [$validPermId],
        ])->assertStatus(201);
        $roleId = (int) $createRes->json('data.id');

        $this->putJson("/api/v1/roles/{$roleId}", [
            'permission_ids' => [999999],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['permission_ids.0']);

        $this->assertDatabaseHas('role_permissions', [
            'role_id' => $roleId,
            'permission_id' => $validPermId,
        ]);
    }

    public function test_rbac_05_roles_permissions_matrix_is_dynamic_and_tenant_scoped(): void
    {
        $tenantA = $this->createTenant('Matrix Org A', 'matrix-org-a');
        $tenantB = $this->createTenant('Matrix Org B', 'matrix-org-b');

        $adminA = $this->createTenantUser($tenantA, 'organization');
        $adminB = $this->createTenantUser($tenantB, 'organization');

        $perm = DB::table('permissions')
            ->whereRaw("LOWER(slug) NOT LIKE 'platform.%'")
            ->first(['id', 'slug']);
        $this->assertNotNull($perm);

        // Tenant A creates custom role
        Sanctum::actingAs($adminA, ['*']);
        $roleARes = $this->postJson('/api/v1/roles', [
            'name' => 'Shift Auditor A',
            'permission_ids' => [(int) $perm->id],
        ])->assertStatus(201);
        $slugA = $roleARes->json('data.slug');

        // Tenant B creates custom role
        Sanctum::actingAs($adminB, ['*']);
        $roleBRes = $this->postJson('/api/v1/roles', [
            'name' => 'Secret Role B',
            'permission_ids' => [(int) $perm->id],
        ])->assertStatus(201);
        $slugB = $roleBRes->json('data.slug');

        // Tenant A queries GET /api/v1/roles/permissions
        Sanctum::actingAs($adminA, ['*']);
        $matrixRes = $this->getJson('/api/v1/roles/permissions')->assertOk();
        $data = $matrixRes->json('data');

        $this->assertArrayHasKey($slugA, $data);
        $this->assertSame('Shift Auditor A', $data[$slugA]['name']);
        $this->assertContains($perm->slug, $data[$slugA]['capabilities']);
        $this->assertArrayNotHasKey($slugB, $data);
        $this->assertArrayNotHasKey('super_admin', $data);
    }

    public function test_rbac_06_duplicate_role_slugs_do_not_overwrite_entries_in_permissions_matrix(): void
    {
        $tenantId = $this->createTenant('Duplicate Slug Org', 'duplicate-slug-org');
        $admin = $this->createTenantUser($tenantId, 'organization');

        $perm = DB::table('permissions')
            ->whereRaw("LOWER(slug) NOT LIKE 'platform.%'")
            ->first(['id', 'slug']);
        $this->assertNotNull($perm);

        // Insert a tenant custom role that shares the exact slug 'cashier' with the system role
        $customCashierId = DB::table('roles')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'company_id' => $tenantId,
            'name' => 'Custom Branch Cashier',
            'slug' => 'cashier',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $customCashierId,
            'permission_id' => $perm->id,
        ]);

        Sanctum::actingAs($admin, ['*']);
        $res = $this->getJson('/api/v1/roles/permissions')->assertOk();
        $data = $res->json('data');

        // System role keeps canonical 'cashier' key; tenant duplicate is disambiguated as 'cashier#{id}'
        $this->assertArrayHasKey('cashier', $data);
        $this->assertTrue($data['cashier']['is_system']);
        $this->assertArrayHasKey("cashier#{$customCashierId}", $data);
        $this->assertSame('Custom Branch Cashier', $data["cashier#{$customCashierId}"]['name']);
        $this->assertSame('cashier', $data["cashier#{$customCashierId}"]['slug']);
        $this->assertSame($tenantId, $data["cashier#{$customCashierId}"]['tenant_id']);
        $this->assertContains($perm->slug, $data["cashier#{$customCashierId}"]['capabilities']);
    }

    public function test_rbac_07_role_ownership_and_visibility_is_consistent_across_all_three_listing_endpoints(): void
    {
        $tenantA = $this->createTenant('Consistent Org A', 'consistent-org-a');
        $tenantB = $this->createTenant('Consistent Org B', 'consistent-org-b');
        $adminA = $this->createTenantUser($tenantA, 'organization');

        $ownRoleId = DB::table('roles')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantA,
            'company_id' => $tenantA,
            'name' => 'Tenant A Valid Role',
            'slug' => 'tenant_a_valid',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $foreignRoleId = DB::table('roles')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantB,
            'company_id' => $tenantB,
            'name' => 'Tenant B Foreign Role',
            'slug' => 'tenant_b_foreign',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Mismatched tenant_id / company_id ownership must be excluded everywhere
        $mismatchedOwnerRoleId = DB::table('roles')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantA,
            'company_id' => $tenantB,
            'name' => 'Mismatched Owner Role',
            'slug' => 'mismatched_owner',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Even a rogue row flagged is_system=true with foreign tenant_id must not leak
        $rogueSystemFlagRoleId = DB::table('roles')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantB,
            'company_id' => $tenantB,
            'name' => 'Rogue System Flagged Foreign Role',
            'slug' => 'rogue_system_foreign',
            'is_system' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // An unowned custom role (is_system=false, tenant_id=NULL, company_id=NULL) must not leak to tenants
        $unownedCustomRoleId = DB::table('roles')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => null,
            'company_id' => null,
            'name' => 'Unowned Custom Role',
            'slug' => 'unowned_custom_role',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($adminA, ['*']);

        $rolesIds = collect($this->getJson('/api/v1/roles')->assertOk()->json('data'))->pluck('id')->all();
        $adminRolesIds = collect($this->getJson('/api/v1/admin/roles')->assertOk()->json('data'))->pluck('id')->all();
        $matrixIds = collect($this->getJson('/api/v1/roles/permissions')->assertOk()->json('data'))->pluck('id')->all();

        foreach (['roles' => $rolesIds, 'admin/roles' => $adminRolesIds, 'roles/permissions' => $matrixIds] as $endpoint => $ids) {
            $this->assertContains($ownRoleId, $ids, "{$endpoint} should include Tenant A role");
            $this->assertNotContains($foreignRoleId, $ids, "{$endpoint} must exclude Tenant B role");
            $this->assertNotContains($mismatchedOwnerRoleId, $ids, "{$endpoint} must exclude mismatched-owner role");
            $this->assertNotContains($rogueSystemFlagRoleId, $ids, "{$endpoint} must exclude foreign role with is_system=true");
            $this->assertNotContains($unownedCustomRoleId, $ids, "{$endpoint} must exclude unowned custom role");
        }
        $this->getJson("/api/v1/roles/{$ownRoleId}")->assertOk();
        $staff = $this->createTenantUser($tenantA, 'employee');
        $permission = DB::table('permissions')->where('slug', 'pos.checkout')->first();
        $this->assertNotNull($permission);
        foreach ([$unownedCustomRoleId => 'unowned_custom_role', $mismatchedOwnerRoleId => 'mismatched_owner'] as $id => $slug) {
            $this->getJson("/api/v1/roles/{$id}")->assertForbidden();
            $this->postJson("/api/v1/roles/{$id}/clone")->assertNotFound();
            $this->putJson("/api/v1/users/{$staff->id}", ['role' => $slug, 'role_id' => $id])->assertForbidden();
            $this->putJson("/api/v1/users/{$staff->id}", ['role' => $slug])->assertUnprocessable();
            $assignment = ['user_id' => $staff->id, 'tenant_id' => $tenantA, 'role_id' => $id, 'is_active' => true];
            $this->assertDatabaseMissing('user_roles', $assignment);

            // Historical assignments must not grant permissions after the role becomes invalid.
            DB::table('role_permissions')->insert(['role_id' => $id, 'permission_id' => $permission->id]);
            DB::table('user_roles')->insert($assignment);
            $context = UserAuthorizationService::resolveAuthorizationContext($staff->fresh(), null, $tenantA, true);
            $this->assertTrue($context['authorized']);
            $this->assertNotContains($slug, $context['roles']);
            $this->assertNotContains($permission->name ?: $permission->slug, $context['permissions']);
            $this->assertFalse($staff->fresh()->hasRole($slug));
            $this->assertFalse($staff->fresh()->getAllPermissions()->contains('id', $permission->id));
            $this->getJson("/api/v1/users?role={$slug}")->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_rbac_08_permission_validation_uses_single_bulk_database_existence_query(): void
    {
        $tenantId = $this->createTenant('Bulk Perm Org', 'bulk-perm-org');
        $admin = $this->createTenantUser($tenantId, 'organization');
        Sanctum::actingAs($admin, ['*']);

        $permIds = DB::table('permissions')
            ->whereRaw("LOWER(slug) NOT LIKE 'platform.%'")
            ->orderBy('id')
            ->limit(15)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->assertGreaterThanOrEqual(10, count($permIds));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson('/api/v1/roles', [
            'name' => 'Bulk Validated Role',
            'permission_ids' => $permIds,
        ])->assertStatus(201);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $permissionTableQueries = array_filter($queries, function (array $entry): bool {
            $sql = strtolower($entry['query'] ?? '');

            return str_contains($sql, 'from "permissions"') || str_contains($sql, 'from `permissions`');
        });

        // Expect at most 2 bulk queries on permissions (1 bulk existence check + 1 platform-permission guard), never N per-item queries
        $this->assertLessThanOrEqual(2, count($permissionTableQueries));
    }

    public function test_rbac_11_and_12_boolean_and_malformed_permission_ids_return_422_and_never_assign_or_500(): void
    {
        $tenantId = $this->createTenant('Strict Perm Org', 'strict-perm-org');
        $admin = $this->createTenantUser($tenantId, 'organization');
        Sanctum::actingAs($admin, ['*']);

        $validPermId = (int) DB::table('permissions')
            ->whereRaw("LOWER(slug) NOT LIKE 'platform.%'")
            ->value('id');

        $baseRoleRes = $this->postJson('/api/v1/roles', [
            'name' => 'Protected Role',
            'permission_ids' => [$validPermId],
        ])->assertStatus(201);
        $roleId = (int) $baseRoleRes->json('data.id');

        // RBAC-11 (booleans) + RBAC-12 (malformed scalars, nulls, arrays, objects, zero, negatives, floats)
        $badPayloads = [
            'bool_true' => [true],
            'bool_false' => [false],
            'null_elem' => [null],
            'nested_array' => [[1]],
            'nested_object' => [['id' => 1]],
            'zero' => [0],
            'negative' => [-1],
            'float' => [1.5],
            'empty_string' => [''],
            'whitespace_only' => ['   '],
            'leading_zero' => ['01'],
            'sql_like_string' => ['1; DROP TABLE roles'],
        ];

        foreach ($badPayloads as $label => $ids) {
            $this->postJson('/api/v1/roles', [
                'name' => "Bad Create {$label}",
                'permission_ids' => $ids,
            ])->assertStatus(422, "POST /roles with {$label} must return 422")
                ->assertJsonValidationErrors(['permission_ids.0']);

            $this->putJson("/api/v1/roles/{$roleId}", [
                'permission_ids' => $ids,
            ])->assertStatus(422, "PUT /roles/{id} with {$label} must return 422")
                ->assertJsonValidationErrors(['permission_ids.0']);
        }

        // Verify original role permissions were never corrupted by any rejected payload
        $this->assertSame(
            [$validPermId],
            DB::table('role_permissions')->where('role_id', $roleId)->pluck('permission_id')->map(fn ($id) => (int) $id)->all()
        );
    }
}

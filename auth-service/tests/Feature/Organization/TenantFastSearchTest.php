<?php

namespace Tests\Feature\Organization;

use App\Models\Auth\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantFastSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function actingAsPlatformSuperAdmin(): User
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'company_code' => 'CB-PLAT01',
            'name' => 'Platform HQ',
            'slug' => 'platform-hq',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $admin = User::factory()->create([
            'tenant_id' => $tenantId,
            'role' => 'super_admin',
        ]);

        $roleId = DB::table('roles')->where('slug', 'super_admin')->whereNull('tenant_id')->value('id');
        DB::table('user_roles')->insert([
            'user_id' => $admin->id,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($admin, ['*']);

        return $admin;
    }

    public function test_super_admin_can_search_organizations_by_company_code_store_owner_and_phone(): void
    {
        $this->actingAsPlatformSuperAdmin();

        $owner = User::factory()->create([
            'name' => 'Senghorng Owner',
            'email' => 'senghorng.owner@example.com',
            'phone' => '+85570890621',
        ]);

        $tenantId = DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'company_code' => 'CB-GRYPMK',
            'name' => 'Toul Kork Mart',
            'slug' => 'toul-kork-mart',
            'email' => 'mart@example.com',
            'phone' => '+85570890621',
            'owner_user_id' => $owner->id,
            'status' => 'trial',
            'client_tier' => 'business_runner',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('outlets')->insert([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'name' => 'BKK1 Flagship Store',
            'code' => 'STR-BKK1',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Search by company_code (CB-GRYPMK)
        $this->getJson('/api/v1/super-admin/tenants?q=CB-GRYPMK')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.company_code', 'CB-GRYPMK');

        // Search by Store/Outlet name
        $this->getJson('/api/v1/super-admin/tenants?q=BKK1+Flagship')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.company_code', 'CB-GRYPMK');

        // Search by Workspace Owner name
        $this->getJson('/api/v1/super-admin/tenants?q=Senghorng+Owner')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.company_code', 'CB-GRYPMK');

        // Search by phone
        $this->getJson('/api/v1/super-admin/tenants?q=85570890621')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.company_code', 'CB-GRYPMK');
    }
}

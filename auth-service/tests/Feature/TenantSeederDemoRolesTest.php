<?php

namespace Tests\Feature;

use App\Models\Auth\User;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TenantSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TenantSeederDemoRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_seeder_assigns_tenant_scoped_roles_idempotently_to_sunny_cafe_demo_accounts(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(TenantSeeder::class);
        // Re-run to verify idempotency and zero duplicate role assignments
        $this->seed(TenantSeeder::class);

        $tenant = DB::table('tenants')->where('slug', 'sunny-cafe-pp')->first();
        $this->assertNotNull($tenant);

        $outlet = DB::table('outlets')
            ->where('tenant_id', $tenant->id)
            ->where('code', 'TK-01')
            ->first();
        $this->assertNotNull($outlet);

        $admin = User::where('email', 'admin@sunnycafe.kh')->firstOrFail();
        $cashier = User::where('email', 'cashier@sunnycafe.kh')->firstOrFail();

        $this->assertTrue((bool) $admin->is_active);
        $this->assertSame('organization', $admin->role);
        $this->assertSame((int) $tenant->id, (int) $admin->tenant_id);
        $this->assertSame((int) $outlet->id, (int) $admin->outlet_id);

        $this->assertTrue((bool) $cashier->is_active);
        $this->assertSame('cashier', $cashier->role);
        $this->assertSame((int) $tenant->id, (int) $cashier->tenant_id);
        $this->assertSame((int) $outlet->id, (int) $cashier->outlet_id);

        // Verify zero NULL-tenant role rows and exactly 1 active tenant-scoped role row per user
        foreach ([$admin, $cashier] as $demoUser) {
            $nullTenantRoles = DB::table('user_roles')
                ->where('user_id', $demoUser->id)
                ->whereNull('tenant_id')
                ->count();
            $this->assertSame(0, $nullTenantRoles);

            $scopedRoles = DB::table('user_roles')
                ->where('user_id', $demoUser->id)
                ->where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->count();
            $this->assertSame(1, $scopedRoles);
        }
    }
}

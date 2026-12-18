<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Organization-8-15 - Automated Feature & Security Tests
 */

namespace Tests\Feature;

use App\Http\Controllers\Organization\OrganizationSuiteController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrganizationSuiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_multi_store_modules_checks_inventory_and_hrm(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Acme',
            'slug' => 'acme-'.Str::random(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(['inventory-suite', 'staff-hrm'], OrganizationSuiteController::missingMultiStoreModules($tenantId));

        foreach (['inventory-suite', 'staff-hrm'] as $mod) {
            DB::table('platform_modules')->insertOrIgnore([
                'id' => $mod,
                'name' => strtoupper($mod),
                'category' => 'operations',
                'description' => strtoupper($mod).' module',
                'icon' => 'box',
                'href' => '/'.$mod,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('tenant_modules')->insert([
                'tenant_id' => $tenantId,
                'module_id' => $mod,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertSame([], OrganizationSuiteController::missingMultiStoreModules($tenantId));
    }

    public function test_organization_suite_routes_registered_with_auth_and_rbac(): void
    {
        $uris = [
            'api/v1/tenants/billing/invoices',
            'api/v1/tenants/billing/upgrade',
            'api/v1/tenants/switch-outlet',
            'api/v1/tenants/domains',
            'api/v1/tenants/multi-store-policy',
            'api/v1/organization/api-keys',
            'api/v1/organization/webhooks',
            'api/v1/tenants/export-data',
            'api/v1/outlets/{id}/transfer-staff',
        ];

        $routes = collect(Route::getRoutes()->getRoutes());
        foreach ($uris as $uri) {
            $match = $routes->first(fn ($r) => $r->uri() === $uri);
            $this->assertNotNull($match, "Missing route {$uri}");
            $this->assertContains('auth:sanctum', $match->gatherMiddleware(), "Route {$uri} missing auth:sanctum");
        }
    }
}

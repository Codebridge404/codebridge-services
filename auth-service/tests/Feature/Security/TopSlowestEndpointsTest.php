<?php

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TopSlowestEndpointsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function createPlatformSuperAdmin(): User
    {
        return User::factory()->inWorkspace()->create([
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);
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

    public function test_aggregation_accuracy_sorting_normalization_and_scramble_exclusion(): void
    {
        $superAdmin = $this->createPlatformSuperAdmin();
        $tenantId = $this->createTenant('Telemetry Org', 'telemetry-org');

        $uuid1 = (string) Str::uuid();
        $uuid2 = (string) Str::uuid();

        DB::table('api_request_logs')->insert([
            // Endpoint A (normalized /api/v1/orders/{id}): 600ms, 800ms, 1000ms -> avg 800.0, max 1000, p95 1000, count 3
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'request_id' => 'ord-1',
                'service_name' => 'operations-service',
                'environment' => 'testing',
                'method' => 'POST',
                'path' => '/api/v1/orders/101',
                'route_name' => 'generated.orders.store',
                'status_code' => 201,
                'duration_ms' => 600,
                'created_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'request_id' => 'ord-2',
                'service_name' => 'operations-service',
                'environment' => 'testing',
                'method' => 'POST',
                'path' => 'api/v1/orders/202',
                'route_name' => 'generated.orders.store',
                'status_code' => 201,
                'duration_ms' => 800,
                'created_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'request_id' => 'ord-3',
                'service_name' => 'operations-service',
                'environment' => 'testing',
                'method' => 'POST',
                'path' => '/api/v1/orders/303',
                'route_name' => null,
                'status_code' => 201,
                'duration_ms' => 1000,
                'created_at' => now(),
            ],
            // Endpoint B (normalized /api/v1/roles/{uuid}): 1200ms, 3400ms -> avg 2300.0, max 3400, p95 3400, count 2 (must sort FIRST by avg_ms desc)
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'request_id' => 'role-1',
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'GET',
                'path' => "/api/v1/roles/{$uuid1}",
                'route_name' => 'roles.show',
                'status_code' => 200,
                'duration_ms' => 1200,
                'created_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'request_id' => 'role-2',
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'GET',
                'path' => "/api/v1/roles/{$uuid2}",
                'route_name' => 'roles.show',
                'status_code' => 200,
                'duration_ms' => 3400,
                'created_at' => now(),
            ],
            // Scramble docs route that must be excluded from API slowest endpoints
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => null,
                'request_id' => 'docs-1',
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'GET',
                'path' => 'docs/api',
                'route_name' => 'scramble.docs.ui',
                'status_code' => 200,
                'duration_ms' => 4200,
                'created_at' => now(),
            ],
        ]);

        Sanctum::actingAs($superAdmin, ['*']);

        $res = $this->getJson('/api/v1/super-admin/infrastructure/slow-queries')->assertOk();
        $byRoute = $res->json('data.by_route');

        $this->assertCount(2, $byRoute);

        // First entry: highest avg_ms (/api/v1/roles/{uuid})
        $this->assertSame('/api/v1/roles/{uuid}', $byRoute[0]['path']);
        $this->assertSame('GET', $byRoute[0]['method']);
        $this->assertSame('auth-service', $byRoute[0]['service_name']);
        $this->assertSame(2, $byRoute[0]['request_count']);
        $this->assertEquals(2300.0, $byRoute[0]['avg_ms']);
        $this->assertEquals(3400.0, $byRoute[0]['p95_ms']);
        $this->assertSame(3400, $byRoute[0]['max_ms']);

        // Second entry: /api/v1/orders/{id} (never 'generated.orders.store' or 'scramble.docs.ui')
        $this->assertSame('/api/v1/orders/{id}', $byRoute[1]['path']);
        $this->assertSame('POST', $byRoute[1]['method']);
        $this->assertSame('operations-service', $byRoute[1]['service_name']);
        $this->assertSame(3, $byRoute[1]['request_count']);
        $this->assertEquals(800.0, $byRoute[1]['avg_ms']);
        $this->assertEquals(1000.0, $byRoute[1]['p95_ms']);
        $this->assertSame(1000, $byRoute[1]['max_ms']);
    }

    public function test_threshold_boundary_500ms_and_null_or_invalid_durations_excluded(): void
    {
        $superAdmin = $this->createPlatformSuperAdmin();
        $tenantId = $this->createTenant('Boundary Org', 'boundary-org');

        DB::table('api_request_logs')->insert([
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'request_id' => 'req-499',
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'GET',
                'path' => '/api/v1/boundary',
                'status_code' => 200,
                'duration_ms' => 499,
                'created_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'request_id' => 'req-500',
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'GET',
                'path' => '/api/v1/boundary',
                'status_code' => 200,
                'duration_ms' => 500,
                'created_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'request_id' => 'req-zero',
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'GET',
                'path' => '/api/v1/boundary',
                'status_code' => 200,
                'duration_ms' => 0,
                'created_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'request_id' => 'req-negative',
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'GET',
                'path' => '/api/v1/boundary',
                'status_code' => 200,
                'duration_ms' => -25,
                'created_at' => now(),
            ],
        ]);

        Sanctum::actingAs($superAdmin, ['*']);

        $res = $this->getJson('/api/v1/super-admin/infrastructure/slow-queries')->assertOk();
        $this->assertSame(500, $res->json('data.threshold_ms'));
        $this->assertCount(1, $res->json('data.items'));
        $this->assertSame('req-500', $res->json('data.items.0.request_id'));
        $this->assertCount(1, $res->json('data.by_route'));
        $this->assertSame(1, $res->json('data.by_route.0.request_count'));
        $this->assertEquals(500.0, $res->json('data.by_route.0.avg_ms'));
    }

    public function test_service_date_range_tenant_filters_and_super_admin_authorization(): void
    {
        $tenantA = $this->createTenant('Filter Org A', 'filter-org-a');
        $tenantB = $this->createTenant('Filter Org B', 'filter-org-b');

        DB::table('api_request_logs')->insert([
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantA,
                'request_id' => 'svc-auth-recent',
                'service_name' => 'auth-service',
                'environment' => 'testing',
                'method' => 'GET',
                'path' => '/api/v1/auth/me',
                'status_code' => 200,
                'duration_ms' => 750,
                'created_at' => now()->subDays(1),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenantB,
                'request_id' => 'svc-ops-old',
                'service_name' => 'operations-service',
                'environment' => 'testing',
                'method' => 'POST',
                'path' => '/api/v1/sales',
                'status_code' => 201,
                'duration_ms' => 1500,
                'created_at' => now()->subDays(10),
            ],
        ]);

        // Unauthenticated -> 401
        $this->getJson('/api/v1/super-admin/infrastructure/slow-queries')->assertStatus(401);

        // Tenant admin -> 403
        $tenantAdmin = User::factory()->inWorkspace()->create([
            'role' => 'organization',
            'tenant_id' => $tenantA,
            'is_active' => true,
        ]);
        Sanctum::actingAs($tenantAdmin, ['*']);
        $this->getJson('/api/v1/super-admin/infrastructure/slow-queries')->assertStatus(403);

        // Platform super admin filters by service + custom date range + tenant_id
        $superAdmin = $this->createPlatformSuperAdmin();
        Sanctum::actingAs($superAdmin, ['*']);

        $fromDate = now()->subDays(12)->toDateString();
        $toDate = now()->subDays(8)->toDateString();

        $opsRes = $this->getJson("/api/v1/super-admin/infrastructure/slow-queries?service=operations-service&from_date={$fromDate}&to_date={$toDate}&tenant_id={$tenantB}")
            ->assertOk();
        $this->assertCount(1, $opsRes->json('data.by_route'));
        $this->assertSame('operations-service', $opsRes->json('data.by_route.0.service_name'));
        $this->assertSame('/api/v1/sales', $opsRes->json('data.by_route.0.path'));

        // Tenant isolation: filtering tenantA with operations-service returns empty
        $emptyRes = $this->getJson("/api/v1/super-admin/infrastructure/slow-queries?service=operations-service&from_date={$fromDate}&to_date={$toDate}&tenant_id={$tenantA}")
            ->assertOk();
        $this->assertCount(0, $emptyRes->json('data.by_route'));

        // Invalid date returns 422
        $this->getJson('/api/v1/super-admin/infrastructure/slow-queries?from_date=not-a-date')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['from_date']);
    }
}

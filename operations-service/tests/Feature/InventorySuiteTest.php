<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: Inventory-Phase-6 - Automated Inventory Suite Feature & Security Tests
 */

namespace Tests\Feature;

use App\Services\Inventory\InventorySuiteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventorySuiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_ean13_check_digit_and_generator(): void
    {
        $this->assertSame(1, InventorySuiteService::ean13CheckDigit('400638133393'));
        $code = InventorySuiteService::generateEan13(12, 45);
        $this->assertSame(13, strlen($code));
        $this->assertSame((int) $code[12], InventorySuiteService::ean13CheckDigit(substr($code, 0, 12)));
    }

    public function test_period_lock_rejects_closed_month_and_allows_open_month(): void
    {
        DB::table('inventory_periods')->insert([
            'tenant_id' => 10,
            'year' => 2026,
            'month' => 11,
            'status' => 'closed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        InventorySuiteService::assertPeriodOpen(10, '2026-12-05');
        InventorySuiteService::assertPeriodOpen(20, '2026-11-15'); // tenant 20 unaffected

        try {
            InventorySuiteService::assertPeriodOpen(10, '2026-11-15');
            $this->fail('Expected closed period to throw ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('period', $e->errors());
        }
    }

    public function test_webhook_dispatch_queues_hmac_signed_delivery_per_tenant(): void
    {
        $hookId = DB::table('inventory_webhooks')->insertGetId([
            'tenant_id' => 10,
            'url' => 'https://example.com/hook',
            'events' => json_encode(['stock.adjusted']),
            'signing_secret' => 'secret-123',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $queued = InventorySuiteService::dispatchWebhookEvent(10, 'stock.adjusted', ['qty' => -5]);
        $other = InventorySuiteService::dispatchWebhookEvent(20, 'stock.adjusted', ['qty' => -5]);

        $this->assertSame(1, $queued);
        $this->assertSame(0, $other);

        $delivery = DB::table('inventory_webhook_deliveries')->where('webhook_id', $hookId)->first();
        $this->assertNotNull($delivery);
        $this->assertSame(hash_hmac('sha256', (string) $delivery->payload, 'secret-123'), $delivery->signature);
    }

    public function test_inventory_suite_routes_enforce_auth_and_tiered_rbac(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/inventory/'));

        $this->assertGreaterThanOrEqual(50, $routes->count());

        foreach ($routes as $route) {
            $mw = $route->gatherMiddleware();
            $this->assertContains('auth:sanctum', $mw, "Route {$route->uri()} missing auth:sanctum");
            $this->assertContains('module:inventory', $mw, "Route {$route->uri()} missing module:inventory");
        }

        $closeRoute = $routes->first(fn ($r) => $r->uri() === 'api/v1/inventory/periods/close');
        $this->assertNotNull($closeRoute);
        $roleMw = (string) collect($closeRoute->gatherMiddleware())->first(fn ($m) => str_starts_with($m, 'role:'));
        $this->assertStringNotContainsString('inventory_clerk', $roleMw);
        $this->assertStringNotContainsString('cashier', $roleMw);
    }
}

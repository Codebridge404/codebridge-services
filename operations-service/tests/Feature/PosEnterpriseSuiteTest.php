<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-19
 * Task: POS-Enterprise-Suite (BE #26–#33, #37–#42) - Automated POS Enterprise Suite Feature & Security Tests
 */

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Pos\PosHospitalityController;
use App\Models\User;
use App\Services\Finance\FinanceLedgerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosEnterpriseSuiteTest extends TestCase
{
    use RefreshDatabase;

    private int $nextUserId = 100;

    private function actingUser(int $tenantId, string $role = 'outlet_manager', ?string $pin = null): User
    {
        $user = User::factory()->make([
            'tenant_id' => (string) $tenantId,
            'role' => $role,
            'pin_code' => $pin !== null ? Hash::make($pin) : null,
        ]);
        $user->id = $this->nextUserId++;
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function seedOutlet(int $tenantId, string $code = 'OUT-1'): int
    {
        return DB::table('outlets')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => "Outlet {$code}",
            'code' => "{$code}-{$tenantId}",
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_unauthenticated_requests_return_401(): void
    {
        $this->getJson('/api/v1/pos/tips/summary')->assertStatus(401);
        $this->getJson('/api/v1/pos/tables/reservations')->assertStatus(401);
        $this->getJson('/api/v1/pos/kds/routes')->assertStatus(401);
        $this->getJson('/api/v1/pos/promotions/time-based')->assertStatus(401);
        $this->getJson('/api/v1/pos/gift-cards')->assertStatus(401);
        $this->getJson('/api/v1/pos/hardware/printers')->assertStatus(401);
        $this->getJson('/api/v1/pos/loyalty/customer-profile?q=test')->assertStatus(401);
        $this->getJson('/api/v1/pos/shifts/links')->assertStatus(401);
        $this->getJson('/api/v1/pos/online-orders')->assertStatus(401);
        $this->getJson('/api/v1/pos/registers')->assertStatus(401);
        $this->getJson('/api/v1/barcodes/2012345015009')->assertStatus(401);
    }

    public function test_all_pos_suite_routes_require_auth_and_pos_module(): void
    {
        $expectedUris = [
            'api/v1/pos/tips',
            'api/v1/pos/tips/summary',
            'api/v1/pos/tables/reservations',
            'api/v1/pos/tables/reservations/{id}',
            'api/v1/pos/kds/routes',
            'api/v1/pos/kds/route',
            'api/v1/pos/promotions/time-based',
            'api/v1/pos/promotions/time-based/{id}',
            'api/v1/pos/gift-cards',
            'api/v1/pos/gift-cards/lookup',
            'api/v1/pos/store-credit/redeem',
            'api/v1/pos/hardware/printers',
            'api/v1/pos/hardware/print-job',
            'api/v1/pos/supervisors/override',
            'api/v1/pos/sales/{id}/void',
            'api/v1/pos/loyalty/customer-profile',
            'api/v1/pos/products/{productId}/modifiers',
            'api/v1/pos/shifts/links',
            'api/v1/pos/shifts/{shiftId}/sync-link',
            'api/v1/pos/online-orders',
            'api/v1/pos/online-orders/{id}/dispatch',
            'api/v1/pos/registers',
            'api/v1/pos/registers/{id}',
            'api/v1/barcodes/{code}',
        ];

        $routes = collect(Route::getRoutes()->getRoutes());
        foreach ($expectedUris as $uri) {
            $matching = $routes->filter(fn ($r) => $r->uri() === $uri);
            $this->assertGreaterThanOrEqual(1, $matching->count(), "Missing route: {$uri}");
            foreach ($matching as $route) {
                $mw = $route->gatherMiddleware();
                $this->assertContains('auth:sanctum', $mw, "Route {$uri} missing auth:sanctum");
                $this->assertContains('module:pos', $mw, "Route {$uri} missing module:pos");
            }
        }
    }

    public function test_tip_recording_and_pooling_summary_math_with_tenant_isolation(): void
    {
        $this->actingUser(10, 'cashier');

        $this->postJson('/api/v1/pos/tips', [
            'waitstaff_id' => 101,
            'waitstaff_name' => 'Sokha',
            'tip_amount' => 5.50,
            'service_charge' => 2.00,
        ])->assertStatus(201);

        $this->postJson('/api/v1/pos/tips', [
            'waitstaff_id' => 101,
            'waitstaff_name' => 'Sokha',
            'tip_amount' => 4.50,
            'service_charge' => 1.00,
        ])->assertStatus(201);

        $this->postJson('/api/v1/pos/tips', [
            'waitstaff_id' => 102,
            'waitstaff_name' => 'Dara',
            'tip_amount' => 3.00,
        ])->assertStatus(201);

        // Tenant 20 tip must NOT pollute tenant 10 summary
        DB::table('pos_tips')->insert([
            'tenant_id' => 20,
            'waitstaff_id' => 201,
            'waitstaff_name' => 'Other',
            'tip_amount' => 999.00,
            'service_charge' => 100.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $res = $this->getJson('/api/v1/pos/tips/summary')->assertStatus(200);
        $this->assertSame(13.0, (float) $res->json('data.total_tips'));
        $this->assertSame(3.0, (float) $res->json('data.total_service_charge'));
        $this->assertSame(16.0, (float) $res->json('data.combined_total'));
        $this->assertSame(3, $res->json('data.transaction_count'));
        $this->assertSame('Sokha', $res->json('data.by_waitstaff.0.waitstaff_name'));
        $this->assertSame(10.0, (float) $res->json('data.by_waitstaff.0.tip_total'));
    }

    public function test_gift_card_issue_lookup_pin_check_redeem_and_insufficient_balance(): void
    {
        $this->actingUser(10, 'cashier');

        $issue = $this->postJson('/api/v1/pos/gift-cards', [
            'pin' => '4829',
            'initial_balance' => 50.00,
        ])->assertStatus(201);

        $code = $issue->json('data.code');
        $this->assertSame(16, strlen($code));
        $this->assertArrayNotHasKey('pin_hash', $issue->json('data'));

        // List & Lookup must never expose pin_hash
        $list = $this->getJson('/api/v1/pos/gift-cards')->assertStatus(200);
        $this->assertArrayNotHasKey('pin_hash', $list->json('data.0'));

        $lookup = $this->getJson("/api/v1/pos/gift-cards/lookup?code={$code}")->assertStatus(200);
        $this->assertArrayNotHasKey('pin_hash', $lookup->json('data.card'));

        // Wrong PIN rejected with 403
        $this->postJson('/api/v1/pos/store-credit/redeem', [
            'code' => $code,
            'pin' => '0000',
            'amount' => 10.00,
        ])->assertStatus(403);

        // Over-redemption rejected with 422
        $this->postJson('/api/v1/pos/store-credit/redeem', [
            'code' => $code,
            'pin' => '4829',
            'amount' => 60.00,
        ])->assertStatus(422);

        // Valid redemption
        $redeem = $this->postJson('/api/v1/pos/store-credit/redeem', [
            'code' => $code,
            'pin' => '4829',
            'amount' => 20.00,
        ])->assertStatus(200);
        $this->assertSame(30.0, (float) $redeem->json('data.balance_after'));

        // Cross-tenant lookup returns 404
        $this->actingUser(20, 'cashier');
        $this->getJson("/api/v1/pos/gift-cards/lookup?code={$code}")->assertStatus(404);
    }

    public function test_promotion_active_window_evaluation(): void
    {
        $promo = (object) [
            'is_active' => true,
            'starts_at' => '2026-12-01',
            'ends_at' => '2026-12-31',
            'days_of_week' => json_encode(['mon', 'fri']),
            'start_time' => '16:00',
            'end_time' => '19:00',
        ];

        // Friday 2026-12-18 17:30 -> active
        $this->assertTrue(PosHospitalityController::evaluatePromotionActive($promo, Carbon::parse('2026-12-18 17:30:00')));
        // Friday 2026-12-18 15:59 -> inactive
        $this->assertFalse(PosHospitalityController::evaluatePromotionActive($promo, Carbon::parse('2026-12-18 15:59:00')));
        // Saturday 2026-12-19 17:30 -> wrong day
        $this->assertFalse(PosHospitalityController::evaluatePromotionActive($promo, Carbon::parse('2026-12-19 17:30:00')));

        // Overnight happy hour (22:00 - 02:00)
        $overnight = (object) [
            'is_active' => true,
            'starts_at' => null,
            'ends_at' => null,
            'days_of_week' => null,
            'start_time' => '22:00',
            'end_time' => '02:00',
        ];
        $this->assertTrue(PosHospitalityController::evaluatePromotionActive($overnight, Carbon::parse('2026-12-19 23:15:00')));
        $this->assertTrue(PosHospitalityController::evaluatePromotionActive($overnight, Carbon::parse('2026-12-19 01:30:00')));
        $this->assertFalse(PosHospitalityController::evaluatePromotionActive($overnight, Carbon::parse('2026-12-19 12:00:00')));
    }

    public function test_ean13_variable_weight_barcode_parser(): void
    {
        $this->actingUser(10, 'cashier');

        DB::table('products')->insert([
            'tenant_id' => 10,
            'name' => 'Wagyu Beef Ribeye',
            'sku' => '12345',
            'barcode' => '12345',
            'selling_price' => 40.00,
            'cost_price' => 25.00,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 20 + 12345 (SKU) + 01500 (1.5 kg) + 9 (check digit)
        $res = $this->getJson('/api/v1/barcodes/2012345015009')->assertStatus(200);
        $this->assertTrue($res->json('data.is_variable_weight'));
        $this->assertSame('12345', $res->json('data.sku_prefix'));
        $this->assertSame(1.5, (float) $res->json('data.weight_kg'));
        $this->assertSame(60.0, (float) $res->json('data.embedded_price'));
        $this->assertSame('Wagyu Beef Ribeye', $res->json('data.product.name'));
    }

    public function test_register_duplicate_422_and_active_shift_reporting(): void
    {
        $user = $this->actingUser(10, 'outlet_manager');
        $outletId = $this->seedOutlet(10, 'MAIN');

        $reg = $this->postJson('/api/v1/pos/registers', [
            'outlet_id' => $outletId,
            'name' => 'Front Till 1',
            'code' => 'REG-01',
        ])->assertStatus(201);
        $regId = $reg->json('data.id');

        // Duplicate code per outlet -> 422
        $this->postJson('/api/v1/pos/registers', [
            'outlet_id' => $outletId,
            'name' => 'Duplicate Till',
            'code' => 'reg-01',
        ])->assertStatus(422);

        // Open shift attached to register
        $shiftId = DB::table('shifts')->insertGetId([
            'tenant_id' => 10,
            'outlet_id' => $outletId,
            'register_id' => $regId,
            'user_id' => $user->id,
            'opened_at' => now(),
            'opening_float' => 100.00,
            'expected_cash' => 100.00,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $list = $this->getJson('/api/v1/pos/registers')->assertStatus(200);
        $found = collect($list->json('data'))->firstWhere('id', $regId);
        $this->assertNotNull($found);
        $this->assertSame($shiftId, $found['active_shift_id']);
        $this->assertSame($user->id, $found['active_cashier_id']);
    }

    public function test_supervisor_pin_override_and_sale_void(): void
    {
        $manager = $this->actingUser(10, 'outlet_manager', '7742');
        $outletId = $this->seedOutlet(10, 'VOID');

        $saleId = DB::table('sales')->insertGetId([
            'tenant_id' => 10,
            'outlet_id' => $outletId,
            'register_id' => 1,
            'user_id' => $manager->id,
            'receipt_number' => 'RCP-VOID-001',
            'idempotency_key' => 'idem-void-001',
            'subtotal' => 25.00,
            'tax_total' => 2.50,
            'discount_total' => 0.00,
            'grand_total' => 27.50,
            'currency' => 'USD',
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Bad PIN -> 403
        $this->postJson("/api/v1/pos/sales/{$saleId}/void", [
            'pin' => '1234',
            'reason' => 'Wrong PIN test',
        ])->assertStatus(403);

        // Correct PIN -> voided
        $this->postJson("/api/v1/pos/sales/{$saleId}/void", [
            'pin' => '7742',
            'reason' => 'Customer cancelled order',
        ])->assertStatus(200)->assertJsonPath('data.status', 'voided');

        // Double void -> 422
        $this->postJson("/api/v1/pos/sales/{$saleId}/void", [
            'pin' => '7742',
            'reason' => 'Already voided',
        ])->assertStatus(422);
    }

    public function test_shift_sync_link_posts_gl_and_calculates_commission(): void
    {
        $user = $this->actingUser(10, 'outlet_manager');
        $outletId = $this->seedOutlet(10, 'LINK');
        FinanceLedgerService::importGdtCoaPreset('10');

        $shiftId = DB::table('shifts')->insertGetId([
            'tenant_id' => 10,
            'outlet_id' => $outletId,
            'register_id' => 1,
            'user_id' => $user->id,
            'opened_at' => now(),
            'opening_float' => 100.00,
            'expected_cash' => 210.00,
            'status' => 'closed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sales')->insert([
            'tenant_id' => 10,
            'outlet_id' => $outletId,
            'register_id' => 1,
            'shift_id' => $shiftId,
            'user_id' => $user->id,
            'receipt_number' => 'RCP-LINK-001',
            'idempotency_key' => 'idem-link-001',
            'subtotal' => 100.00,
            'tax_total' => 10.00,
            'discount_total' => 0.00,
            'grand_total' => 110.00,
            'currency' => 'USD',
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('pos_tips')->insert([
            'tenant_id' => 10,
            'shift_id' => $shiftId,
            'tip_amount' => 15.00,
            'service_charge' => 5.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $res = $this->postJson("/api/v1/pos/shifts/{$shiftId}/sync-link", [
            'commission_rate' => 5.0,
        ])->assertStatus(200);

        $this->assertSame(110.0, (float) $res->json('data.total_sales'));
        $this->assertSame(20.0, (float) $res->json('data.total_tips'));
        $this->assertSame(5.5, (float) $res->json('data.commission_amount'));
        $this->assertSame('posted', $res->json('data.gl_status'));
        $this->assertNotNull($res->json('data.gl_journal_id'));
    }

    public function test_online_order_dispatch_creates_kds_ticket_and_loyalty_redeem_guards_balance(): void
    {
        $this->actingUser(10, 'cashier');

        $orderId = DB::table('online_orders')->insertGetId([
            'tenant_id' => 10,
            'order_number' => 'ONL-2026-0001',
            'customer_name' => 'Test Guest',
            'customer_phone' => '012345678',
            'delivery_type' => 'delivery',
            'subtotal' => 10.00,
            'tax_amount' => 1.00,
            'delivery_fee' => 1.50,
            'grand_total' => 12.50,
            'fulfillment_status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('online_order_lines')->insert([
            'tenant_id' => 10,
            'online_order_id' => $orderId,
            'product_id' => 1,
            'product_name' => 'Iced Latte',
            'quantity' => 2,
            'unit_price' => 5.00,
            'subtotal' => 10.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $dispatch = $this->postJson("/api/v1/pos/online-orders/{$orderId}/dispatch", [
            'status' => 'accepted',
            'station' => 'bar',
        ])->assertStatus(200);
        $this->assertNotNull($dispatch->json('data.kds_ticket_id'));

        $customerId = DB::table('customers')->insertGetId([
            'tenant_id' => 10,
            'name' => 'VIP Guest',
            'code' => 'CUST-001',
            'phone' => '099888777',
            'loyalty_points' => 600,
            'total_spent' => 600.00,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $profile = $this->getJson('/api/v1/pos/loyalty/customer-profile?q=099888777')->assertStatus(200);
        $this->assertSame('Gold', $profile->json('data.0.tier'));
        $this->assertSame(6.0, (float) $profile->json('data.0.cash_value'));

        $this->postJson('/api/v1/pos/loyalty/customer-profile', [
            'customer_id' => $customerId,
            'points' => 700,
        ])->assertStatus(422);

        $redeem = $this->postJson('/api/v1/pos/loyalty/customer-profile', [
            'customer_id' => $customerId,
            'points' => 200,
        ])->assertStatus(200);
        $this->assertSame(400, $redeem->json('data.balance_after'));
        $this->assertSame('Silver', $redeem->json('data.tier'));
    }
}

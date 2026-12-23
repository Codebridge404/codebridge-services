<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-19
 * Task: POS-Enterprise-Suite (BE #26–#33, #37–#42) - Automated POS Enterprise Suite Feature & Security Tests
 */

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Pos\PosHospitalityController;
use App\Models\User;
use App\Services\AuthServiceClient;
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
        config(['services.auth.verify_via_http' => true]);
        $this->withToken('pos-fixture-'.$user->id);
        $auth = $this->mock(AuthServiceClient::class);
        $auth->shouldReceive('approvalRule')->andReturn(null)->byDefault();
        $auth->shouldReceive('authorizeContext')->andReturn([
            'authorized' => true,
            'data' => [
                'user_id' => $user->id, 'tenant_id' => $tenantId,
                'role' => $role, 'roles' => [$role], 'membership_status' => 'active',
                'enabled_modules' => ['pos', 'finance'], 'disabled_modules' => [],
            ],
        ]);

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
        $this->getJson('/api/v1/pos/barcodes/2012345015009')->assertStatus(401);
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
            'api/v1/pos/barcodes/{code}',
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

        $auth = app(AuthServiceClient::class);
        $auth->shouldReceive('activeWaitstaff')->andReturnUsing(fn ($id, $tenant) => $tenant === 10 && in_array($id, [101, 102]));
        $this->postJson('/api/v1/pos/tips', ['waitstaff_id' => 222, 'tip_amount' => 1])->assertUnprocessable();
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

        $this->postJson('/api/v1/pos/gift-cards')->assertForbidden();
        $this->actingUser(10, 'outlet_manager');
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
            'idempotency_key' => 'gc-redeem-1',
            'code' => $code,
            'pin' => '0000',
            'amount' => 10.00,
        ])->assertStatus(403);

        // Over-redemption rejected with 422
        $this->postJson('/api/v1/pos/store-credit/redeem', [
            'idempotency_key' => 'gc-redeem-1',
            'code' => $code,
            'pin' => '4829',
            'amount' => 60.00,
        ])->assertStatus(422);

        // Valid redemption
        $redeem = $this->postJson('/api/v1/pos/store-credit/redeem', [
            'idempotency_key' => 'gc-redeem-1',
            'code' => $code,
            'pin' => '4829',
            'amount' => 20.00,
        ])->assertStatus(200);
        $this->assertSame(30.0, (float) $redeem->json('data.balance_after'));

        $replay = ['idempotency_key' => 'gc-redeem-1', 'code' => $code, 'pin' => '4829', 'amount' => 20];
        $this->postJson('/api/v1/pos/store-credit/redeem', $replay)->assertOk()
            ->assertJsonPath('data.transaction_id', $redeem->json('data.transaction_id'));
        $this->postJson('/api/v1/pos/store-credit/redeem', ['amount' => 15] + $replay)->assertConflict();
        $this->assertSame(1, DB::table('pos_gift_card_transactions')->where('type', 'redeem')->count());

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
        $res = $this->getJson('/api/v1/pos/barcodes/2012345015009')->assertStatus(200);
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

    public function test_void_approval_depends_on_verified_supervisor_identity(): void
    {
        $manager = $this->actingUser(10, 'outlet_manager');
        $auth = app(AuthServiceClient::class);
        $auth->shouldReceive('approvalRule')->with(10, 'pos_voids', 100.0, \Mockery::any())->andReturn([
            'required_role' => 'supervisor', 'require_dual_approval' => true,
        ]);
        $auth->shouldReceive('supervisorIdentity')->andReturnUsing(fn ($pin) => (object) [
            'id' => $pin === '1100' ? 111 : 112, 'name' => 'Reviewer',
            'roles' => [$pin === '3300' ? 'outlet_manager' : 'supervisor'],
        ]);
        $sale = DB::table('sales')->insertGetId(['tenant_id' => 10, 'outlet_id' => $this->seedOutlet(10),
            'register_id' => 1, 'user_id' => $manager->id, 'receipt_number' => 'T001', 'idempotency_key' => 'void-test',
            'subtotal' => 100, 'grand_total' => 100, 'created_at' => now()]);
        $path = "/api/v1/pos/sales/$sale/void";
        $payload = ['reason' => 'Customer cancelled order'];
        $this->postJson($path, ['pin' => '3300'] + $payload)->assertForbidden();
        $payload['approval_id'] = $this->postJson($path, ['pin' => '1100'] + $payload)->assertStatus(202)->json('data.approval_id');
        $this->postJson($path, ['pin' => '1100'] + $payload)->assertForbidden();
        $this->assertDatabaseHas('sales', ['id' => $sale, 'status' => 'completed']);
        $this->postJson($path, ['pin' => '2200'] + $payload)->assertOk();
        $this->assertDatabaseHas('sales', ['id' => $sale, 'status' => 'voided']);
    }

    public function test_supervisor_pin_override_and_sale_void(): void
    {
        $manager = $this->actingUser(10, 'outlet_manager');
        $auth = app(AuthServiceClient::class);
        $auth->shouldReceive('supervisorIdentity')->andReturnUsing(fn ($pin, $token, $appKey, $tenant) => $pin === '7742' && $tenant === '10' ? (object) ['id' => 111, 'name' => 'Supervisor'] : null);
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

        $scope = ['tenant_id' => 10, 'sale_id' => $saleId];
        $customer = DB::table('customers')->insertGetId(['tenant_id' => 10, 'name' => 'Test', 'code' => 'VOID-C', 'loyalty_points' => 80, 'total_spent' => 27.5]);
        DB::table('sales')->where('id', $saleId)->update(['customer_id' => $customer]);
        DB::table('sale_lines')->insert($scope + ['product_id' => 11, 'product_name' => 'Tea', 'unit_price' => 12.5, 'quantity' => 2, 'subtotal' => 25]);
        DB::table('inventory_balances')->insert(['tenant_id' => 10, 'outlet_id' => $outletId, 'product_id' => 11,
            'on_hand' => 4, 'reserved' => 1, 'available' => 3]);
        DB::table('payments')->insert($scope + ['amount' => 27.5, 'tender_type' => 'cash', 'status' => 'paid']);
        DB::table('restaurant_tables')->insert(['tenant_id' => 10, 'active_sale_id' => $saleId, 'name' => 'A', 'status' => 'occupied']);
        DB::table('kds_tickets')->insert($scope + ['ticket_number' => 'V1', 'items' => '[]']);
        foreach (['refunded', 'partially_refunded', 'split_parent'] as $state) {
            DB::table('sales')->where('id', $saleId)->update(['status' => $state]);
            $this->postJson("/api/v1/pos/sales/$saleId/void", ['pin' => '7742', 'reason' => 'Do not void'])->assertUnprocessable();
        }
        DB::table('sales')->where('id', $saleId)->update(['status' => 'completed']);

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

        $this->assertDatabaseHas('payments', $scope + ['status' => 'voided']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => 11, 'on_hand' => 6, 'available' => 5]);
        $this->assertDatabaseHas('inventory_movements', ['reference_type' => 'SaleVoid', 'quantity_change' => 2]);
        $this->assertDatabaseHas('customers', ['id' => $customer, 'loyalty_points' => 53, 'total_spent' => 0]);
        $this->assertDatabaseHas('restaurant_tables', ['name' => 'A', 'status' => 'vacant', 'active_sale_id' => null]);
        $this->assertDatabaseHas('kds_tickets', $scope + ['status' => 'cancelled']);
        $this->assertDatabaseHas('pos_supervisor_overrides', ['supervisor_user_id' => 111, 'approved' => true]);

        // Double void -> 422
        $this->postJson("/api/v1/pos/sales/{$saleId}/void", [
            'pin' => '7742',
            'reason' => 'Already voided',
        ])->assertStatus(422);
    }

    public function test_shift_sync_link_posts_gl_and_calculates_commission(): void
    {
        $user = $this->actingUser(10, 'accountant');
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

        $sale = DB::table('sales')->where('shift_id', $shiftId)->value('id');
        DB::table('pos_tips')->insert(['tenant_id' => 10, 'sale_id' => $sale, 'tip_amount' => 2, 'service_charge' => 1]);
        $this->actingUser(10, 'outlet_manager');
        $this->postJson("/api/v1/pos/shifts/$shiftId/sync-link")->assertForbidden();
        $this->actingUser(10, 'accountant');
        DB::table('shifts')->where('id', $shiftId)->update(['status' => 'open']);
        $this->postJson("/api/v1/pos/shifts/$shiftId/sync-link")->assertUnprocessable();
        DB::table('shifts')->where('id', $shiftId)->update(['status' => 'closed', 'closed_at' => now()->subDays(2)]);
        $res = $this->postJson("/api/v1/pos/shifts/{$shiftId}/sync-link", [
            'commission_rate' => 5.0,
        ])->assertStatus(200);

        $this->assertSame(110.0, (float) $res->json('data.total_sales'));
        $this->assertSame(23.0, (float) $res->json('data.total_tips'));
        $this->assertSame(5.5, (float) $res->json('data.commission_amount'));
        $this->assertSame('posted', $res->json('data.gl_status'));
        $this->assertNotNull($res->json('data.gl_journal_id'));
        $this->postJson('/api/v1/finance/integrations/pos-shift-post', ['shift_id' => $shiftId])->assertCreated()
            ->assertJsonPath('data.id', $res->json('data.gl_journal_id'));
        $this->assertDatabaseCount('finance_journals', 1);
        $this->assertDatabaseHas('finance_journals', ['entry_date' => now()->subDays(2)->toDateString()]);
        $this->assertEquals(133, DB::table('finance_journal_lines')->sum('debit'));
        $this->assertEquals(133, DB::table('finance_journal_lines')->sum('credit'));
        $this->actingUser(10, 'outlet_manager');
        app(AuthServiceClient::class)->shouldReceive('supervisorIdentity')->andReturn((object) ['id' => 12, 'name' => 'Approver']);
        $this->postJson("/api/v1/pos/sales/$sale/void", ['pin' => '7742', 'reason' => 'Void after close'])->assertOk();
        $this->assertDatabaseHas('finance_journals', ['source_type' => 'pos_sale_void', 'source_id' => $sale]);
        $this->assertSame(2, DB::table('finance_journals')->count());
        $voidJournal = DB::table('finance_journals')->where('source_type', 'pos_sale_void')->value('id');
        $this->assertEquals(113, DB::table('finance_journal_lines')->where('journal_id', $voidJournal)->sum('credit'));
        $this->actingUser(10, 'accountant');
        $this->postJson("/api/v1/pos/shifts/$shiftId/sync-link")->assertOk()->assertJsonPath('data.total_tips', fn ($tips) => (float) $tips === 20.0);
        $this->assertDatabaseCount('finance_journals', 2);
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

        DB::table('online_order_lines')->insert([
            'tenant_id' => 20, 'online_order_id' => $orderId, 'product_id' => 2, 'product_name' => 'Foreign item',
            'quantity' => 1, 'unit_price' => 5, 'subtotal' => 5,
        ]);
        DB::table('online_orders')->where('id', $orderId)->update(['payment_method' => 'cash']);
        $url = "/api/v1/pos/online-orders/$orderId/dispatch";
        $this->postJson($url, ['status' => 'completed'])->assertUnprocessable();
        $dispatch = $this->postJson("/api/v1/pos/online-orders/{$orderId}/dispatch", [
            'status' => 'accepted',
            'station' => 'bar',
        ])->assertStatus(200);
        $this->assertNotNull($dispatch->json('data.kds_ticket_id'));
        $dispatch->assertJsonPath('data.fulfillment_status', 'confirmed');
        $this->assertCount(1, json_decode(DB::table('kds_tickets')->value('items'), true));
        foreach (['preparing', 'ready', 'completed'] as $status) {
            $this->postJson($url, ['status' => $status])->assertOk();
        }
        $this->assertDatabaseHas('online_orders', ['id' => $orderId, 'payment_status' => 'paid']);
        $this->postJson($url, ['status' => 'accepted'])->assertUnprocessable();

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
            'idempotency_key' => 'loyalty-1',
            'customer_id' => $customerId,
            'points' => 700,
        ])->assertStatus(422);

        $redeem = $this->postJson('/api/v1/pos/loyalty/customer-profile', [
            'idempotency_key' => 'loyalty-1',
            'customer_id' => $customerId,
            'points' => 200,
        ])->assertStatus(200);
        $this->assertSame(400, $redeem->json('data.balance_after'));
        $this->assertSame('Silver', $redeem->json('data.tier'));
        $body = ['customer_id' => $customerId, 'points' => 200, 'idempotency_key' => 'loyalty-1'];
        $this->postJson('/api/v1/pos/loyalty/customer-profile', $body)->assertOk()->assertJsonPath('data.balance_after', 400);
        DB::table('pos_loyalty_settings')->where('tenant_id', 10)->update(['is_active' => false]);
        $this->postJson('/api/v1/pos/loyalty/customer-profile', ['idempotency_key' => 'loyalty-2'] + $body)->assertUnprocessable();
        DB::table('pos_loyalty_settings')->where('tenant_id', 10)->update(['is_active' => true]);
        DB::table('customers')->where('id', $customerId)->update(['is_active' => false]);
        $this->postJson('/api/v1/pos/loyalty/customer-profile', ['idempotency_key' => 'loyalty-2'] + $body)->assertUnprocessable();
    }

    public function test_public_catalog_route_and_pin_lockout(): void
    {
        DB::table('products')->insert(['name' => 'Public stock', 'sku' => 'PUBLIC', 'barcode' => '55555555',
            'selling_price' => 8, 'cost_price' => 2, 'is_active' => true]);
        $this->getJson('/api/v1/barcodes/55555555')->assertOk()->assertJsonPath('data.price', fn ($price) => (float) $price === 8.0)
            ->assertJsonMissingPath('data.weight_kg');
        $this->actingUser(10, 'cashier');
        app(AuthServiceClient::class)->shouldReceive('supervisorIdentity')->times(5)->andReturn(null);
        $payload = ['pin' => '1111', 'reason' => 'Test approval', 'action' => 'void_sale'];
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/pos/supervisors/override', $payload)->assertForbidden();
        }
        $this->postJson('/api/v1/pos/sales/1/void', $payload)->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_legacy_register_ownership_and_printer_defaults(): void
    {
        $this->actingUser(10);
        $ours = $this->seedOutlet(10);
        $theirs = $this->seedOutlet(20);
        $id = DB::table('registers')->insertGetId(['outlet_id' => $ours, 'name' => 'Legacy', 'code' => 'LEG']);
        $bad = DB::table('registers')->insertGetId(['outlet_id' => $theirs, 'tenant_id' => 10, 'name' => 'Wrong', 'code' => 'BAD']);
        $this->getJson('/api/v1/pos/registers')->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson("/api/v1/pos/registers/$bad", ['name' => 'Overwrite'])->assertNotFound();
        $body = ['register_id' => $id, 'connection_type' => 'usb', 'is_default' => true];
        foreach (['First', 'Second'] as $name) {
            $this->postJson('/api/v1/pos/hardware/printers', ['name' => $name] + $body)->assertCreated();
        }
        $this->assertDatabaseHas('pos_printers', ['name' => 'First', 'is_default' => false]);
        $this->assertDatabaseHas('pos_printers', ['name' => 'Second', 'is_default' => true]);
        $this->actingUser(10, 'employee');
        foreach (['gift-cards', 'kds/routes', 'hardware/printers', 'loyalty/customer-profile'] as $route) {
            $this->getJson('/api/v1/pos/'.$route)->assertForbidden();
        }
    }

    public function test_hospitality_rejects_invalid_dates_signatures_and_days(): void
    {
        $this->actingUser(10);
        $this->postJson('/api/v1/pos/tips', ['signature_data' => 'data:image/png;base64,ZmFrZQ==', 'tip_amount' => 1])->assertUnprocessable();
        $this->getJson('/api/v1/pos/tables/reservations?date=invalid')->assertUnprocessable();
        $this->getJson('/api/v1/pos/tables/reservations?from=2026-12-10&to=2026-12-01')->assertUnprocessable();
        $body = ['name' => 'Lunch', 'discount_value' => 5];
        foreach ([['days_of_week' => [8]], ['starts_at' => '2026-12-10', 'ends_at' => '2026-12-01']] as $invalid) {
            $this->postJson('/api/v1/pos/promotions/time-based', $body + $invalid)->assertUnprocessable();
        }
    }
}

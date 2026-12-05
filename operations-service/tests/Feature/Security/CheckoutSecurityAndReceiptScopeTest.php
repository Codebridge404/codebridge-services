<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Services\CheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;
use Tests\TestCase;

class CheckoutSecurityAndReceiptScopeTest extends TestCase
{
    use RefreshDatabase;

    private string $authDbPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authDbPath = storage_path('framework/testing_auth_db_' . Str::random(8) . '.sqlite');
        touch($this->authDbPath);

        Config::set('database.connections.auth_db', [
            'driver' => 'sqlite',
            'database' => $this->authDbPath,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        DB::purge('auth_db');

        Schema::connection('auth_db')->create('outlets', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->string('tenant_id')->nullable();
            $table->string('name')->nullable();
            $table->string('address')->nullable();
            $table->string('phone')->nullable();
            $table->string('receipt_header')->nullable();
            $table->string('receipt_footer')->nullable();
            $table->string('receipt_logo_url')->nullable();
            $table->text('terminal_settings')->nullable();
            $table->string('business_type')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        DB::disconnect('auth_db');
        if (isset($this->authDbPath) && file_exists($this->authDbPath)) {
            @unlink($this->authDbPath);
        }
        parent::tearDown();
    }

    private function seedOperationalFixtures(string $tenantId, int $outletId, string $outletUuid, ?string $receiptHeader = null): array
    {
        DB::table('outlets')->insert([
            'id' => $outletId,
            'uuid' => $outletUuid,
            'tenant_id' => $tenantId,
            'name' => "Local {$tenantId} Outlet",
            'code' => strtoupper(Str::random(6)),
            'receipt_header' => $receiptHeader,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $registerId = DB::table('registers')->insertGetId([
            'tenant_id' => $tenantId,
            'outlet_id' => $outletId,
            'name' => 'Reg 1',
            'code' => 'REG1',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productId = DB::table('products')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Latte',
            'sku' => 'LATTE-' . Str::random(6),
            'selling_price' => 3.50,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$registerId, $productId];
    }

    public function test_checkout_never_merges_other_tenants_auth_outlet_with_colliding_numeric_id(): void
    {
        $tenantA = (string) Str::uuid();
        $tenantB = (string) Str::uuid();
        $outletUuidA = (string) Str::uuid();

        [$registerA, $productA] = $this->seedOperationalFixtures($tenantA, 10, $outletUuidA, null);

        // Tenant B owns numeric ID 10 in auth_db
        DB::connection('auth_db')->table('outlets')->insert([
            'id' => 10,
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantB,
            'name' => 'Evil Tenant B',
            'receipt_header' => 'EVIL TENANT B HEADER',
            'terminal_settings' => json_encode(['receiptStartNumber' => 999, 'receiptDigits' => 5]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cashier = new User(['id' => 1, 'tenant_id' => $tenantA]);
        $cashier->id = 1;

        $result = app(CheckoutService::class)->finalizeSale([
            'outlet_id' => 10,
            'register_id' => $registerA,
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $productA, 'quantity' => 1]],
            'payments' => [['tender_type' => 'cash', 'amount' => 3.50]],
        ], $cashier, $tenantA);

        $this->assertNotEquals('EVIL TENANT B HEADER', $result['outlet']->receipt_header);
        $this->assertEquals("Local {$tenantA} Outlet", $result['outlet']->name);
        $this->assertNotEquals('00999', $result['sale']->receipt_number);
        $this->assertEquals('00001', $result['sale']->receipt_number);
    }

    public function test_checkout_applies_same_tenant_auth_branding_by_uuid_and_survives_auth_db_outage(): void
    {
        $tenantA = (string) Str::uuid();
        $outletUuidA = (string) Str::uuid();
        [$registerA, $productA] = $this->seedOperationalFixtures($tenantA, 20, $outletUuidA, 'Local Fallback Header');

        // Auth outlet has DIFFERENT numeric ID (999) but matching UUID + tenant_id
        DB::connection('auth_db')->table('outlets')->insert([
            'id' => 999,
            'uuid' => $outletUuidA,
            'tenant_id' => $tenantA,
            'name' => 'Sunny Cafe Auth Name',
            'receipt_header' => 'Sunny Cafe Official Header',
            'terminal_settings' => json_encode(['receiptStartNumber' => 10, 'receiptDigits' => 5]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cashier = new User(['id' => 1, 'tenant_id' => $tenantA]);
        $cashier->id = 1;

        $res1 = app(CheckoutService::class)->finalizeSale([
            'outlet_id' => 20,
            'register_id' => $registerA,
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $productA, 'quantity' => 1]],
            'payments' => [['tender_type' => 'cash', 'amount' => 3.50]],
        ], $cashier, $tenantA);

        $this->assertEquals('Sunny Cafe Official Header', $res1['outlet']->receipt_header);
        $this->assertEquals(20, $res1['outlet']->id); // numeric ID never overwritten
        $this->assertEquals('00010', $res1['sale']->receipt_number);

        // Simulate auth_db outage
        Config::set('database.connections.auth_db.database', '/nonexistent/path/auth.sqlite');
        DB::purge('auth_db');

        $res2 = app(CheckoutService::class)->finalizeSale([
            'outlet_id' => 20,
            'register_id' => $registerA,
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $productA, 'quantity' => 1]],
            'payments' => [['tender_type' => 'cash', 'amount' => 3.50]],
        ], $cashier, $tenantA);

        $this->assertEquals('Local Fallback Header', $res2['outlet']->receipt_header);
        $this->assertEquals('00011', $res2['sale']->receipt_number);
    }

    public function test_two_tenants_starting_at_same_receipt_number_both_succeed_and_retries_are_idempotent(): void
    {
        $tenantA = (string) Str::uuid();
        $tenantB = (string) Str::uuid();
        $uuidA = (string) Str::uuid();
        $uuidB = (string) Str::uuid();

        [$registerA, $productA] = $this->seedOperationalFixtures($tenantA, 31, $uuidA, 'A');
        [$registerB, $productB] = $this->seedOperationalFixtures($tenantB, 32, $uuidB, 'B');

        foreach ([[$tenantA, $uuidA, 31], [$tenantB, $uuidB, 32]] as [$tId, $uId, $oId]) {
            DB::connection('auth_db')->table('outlets')->insert([
                'id' => $oId,
                'uuid' => $uId,
                'tenant_id' => $tId,
                'terminal_settings' => json_encode(['receiptStartNumber' => 1, 'receiptDigits' => 5]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $cashierA = new User(['id' => 1, 'tenant_id' => $tenantA]);
        $cashierA->id = 1;
        $cashierB = new User(['id' => 2, 'tenant_id' => $tenantB]);
        $cashierB->id = 2;

        $idemA1 = (string) Str::uuid();
        $saleA1 = app(CheckoutService::class)->finalizeSale([
            'outlet_id' => 31,
            'register_id' => $registerA,
            'idempotency_key' => $idemA1,
            'items' => [['product_id' => $productA, 'quantity' => 1]],
            'payments' => [['tender_type' => 'cash', 'amount' => 3.50]],
        ], $cashierA, $tenantA);

        $saleB1 = app(CheckoutService::class)->finalizeSale([
            'outlet_id' => 32,
            'register_id' => $registerB,
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $productB, 'quantity' => 1]],
            'payments' => [['tender_type' => 'cash', 'amount' => 3.50]],
        ], $cashierB, $tenantB);

        $saleA2 = app(CheckoutService::class)->finalizeSale([
            'outlet_id' => 31,
            'register_id' => $registerA,
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $productA, 'quantity' => 1]],
            'payments' => [['tender_type' => 'cash', 'amount' => 3.50]],
        ], $cashierA, $tenantA);

        // Retry with same idempotency_key
        $retryA1 = app(CheckoutService::class)->finalizeSale([
            'outlet_id' => 31,
            'register_id' => $registerA,
            'idempotency_key' => $idemA1,
            'items' => [['product_id' => $productA, 'quantity' => 1]],
            'payments' => [['tender_type' => 'cash', 'amount' => 3.50]],
        ], $cashierA, $tenantA);

        $this->assertEquals('00001', $saleA1['sale']->receipt_number);
        $this->assertEquals('00001', $saleB1['sale']->receipt_number);
        $this->assertEquals('00002', $saleA2['sale']->receipt_number);
        $this->assertNotEquals($saleA1['sale']->internal_reference, $saleB1['sale']->internal_reference);
        $this->assertTrue($retryA1['is_duplicate']);
        $this->assertEquals(2, DB::table('sales')->where('tenant_id', $tenantA)->count());
        $this->assertEquals(1, DB::table('payments')->where('sale_id', $saleA1['sale']->id)->count());
    }

    public function test_cors_restricts_credentialed_preflight_to_owned_origins_only(): void
    {
        $approved = $this->withHeaders([
            'Origin' => 'https://codebridgesfront.codebridge2026.workers.dev',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/api/v1/health');

        $approved->assertHeader('Access-Control-Allow-Origin', 'https://codebridgesfront.codebridge2026.workers.dev');
        $approved->assertHeader('Access-Control-Allow-Credentials', 'true');

        $untrusted = $this->withHeaders([
            'Origin' => 'https://attacker-app.pages.dev',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/api/v1/health');

        $this->assertNull($untrusted->headers->get('Access-Control-Allow-Origin'));
        $this->assertNull($untrusted->headers->get('Access-Control-Allow-Credentials'));
    }
}

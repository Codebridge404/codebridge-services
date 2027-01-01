<?php

namespace Tests\Feature\Billing;

use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Billing\SubscriptionAddon;
use App\Models\Billing\SubscriptionPayment;
use App\Models\Organization\Tenant;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use Database\Seeders\SubscriptionAddonSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionAddonsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private User $superAdmin;

    private PaymentProviderAccount $provider;

    private int $proFamilyId;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-01-01 09:00:00', 'UTC'));

        $this->seed(SubscriptionAddonSeeder::class);

        $this->tenant = Tenant::create([
            'name' => 'Sok Retail Pro',
            'slug' => 'sok-retail-pro',
            'status' => 'active',
        ]);

        $this->owner = User::create([
            'name' => 'Sok Owner',
            'email' => 'owner@sokpro.test',
            'password' => Hash::make('Password123!'),
            'role' => 'organization',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);

        $this->superAdmin = User::create([
            'name' => 'Platform Admin',
            'email' => 'super@sokpro.test',
            'password' => Hash::make('Password123!'),
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);

        $this->provider = PaymentProviderAccount::create([
            'uuid' => (string) Str::uuid(),
            'provider' => 'aba_payway',
            'name' => 'ABA PayWay Sandbox',
            'environment' => 'sandbox',
            'merchant_id' => 'M-ABA-ADDON',
            'api_base_url' => 'https://checkout-sandbox.payway.com.kh',
            'api_key_encrypted' => 'sandbox_key_123',
            'webhook_secret_encrypted' => 'test_secret_123',
            'is_active' => true,
        ]);

        $this->proFamilyId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Professional Family',
            'slug' => 'professional-family',
            'plan_type' => 'family',
            'billing_cycle' => 'monthly',
            'currency' => 'USD',
            'price' => 79.00,
            'grace_period_days' => 14,
            'max_outlets' => 10,
            'max_registers' => 20,
            'max_users' => 50,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('client_tiers')->updateOrInsert(
            ['code' => 'free'],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Free',
                'default_max_outlets' => 1,
                'default_max_users' => 2,
                'default_max_registers' => 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_addon_preview_checkout_activation_idempotency_usage_cancel_and_parent_cancel(): void
    {
        $billingService = app(PlatformSubscriptionPaymentService::class);

        // Activate Professional Family Annual ($790, 10 outlets / 50 users / 20 registers)
        $subCheckout = $billingService->initiateCheckout($this->tenant, $this->proFamilyId, $this->provider, $this->owner->id, null, 'annual');
        $billingService->manualOverridePayment($subCheckout['payment'], 'paid', 'Paid Pro Annual', $this->owner);
        $subUuid = DB::table('tenant_subscriptions')->where('id', $subCheckout['tenant_subscription_id'])->value('uuid');

        $outletAddon = SubscriptionAddon::where('code', 'addon_outlet')->firstOrFail();
        $staffAddon = SubscriptionAddon::where('code', 'addon_staff')->firstOrFail();
        $registerAddon = SubscriptionAddon::where('code', 'addon_register')->firstOrFail();

        Sanctum::actingAs($this->owner);

        // 1. List catalog
        $this->getJson('/api/v1/billing/addons')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        // 2. Preview: +2 outlets ($100), +10 staff ($100), +5 registers ($150) = $350/yr (next renewal $1,140)
        $itemsPayload = [
            ['addon_id' => $outletAddon->id, 'quantity' => 2],
            ['addon_id' => $staffAddon->id, 'quantity' => 10],
            ['addon_id' => $registerAddon->id, 'quantity' => 5],
        ];
        $previewRes = $this->postJson('/api/v1/billing/addons/preview', ['items' => $itemsPayload])->assertOk();
        $this->assertEquals(350.00, (float) $previewRes->json('data.amount_due_now'));
        $this->assertEquals(1140.00, (float) $previewRes->json('data.next_renewal_total'));

        // 3. Checkout -> pending payment MUST NOT increase limits yet
        $checkoutRes = $this->postJson('/api/v1/billing/addons/checkout', [
            'provider_account_id' => $this->provider->id,
            'items' => $itemsPayload,
        ])->assertStatus(201);

        $tenantPending = DB::table('tenants')->find($this->tenant->id);
        $this->assertSame(10, (int) $tenantPending->max_outlets);
        $this->assertSame(50, (int) $tenantPending->max_users);
        $this->assertSame(20, (int) $tenantPending->max_registers);

        // 4. Verify payment -> effective limits jump to 12 / 60 / 25
        $payment = SubscriptionPayment::findOrFail($checkoutRes->json('data.payment.id'));
        $billingService->manualOverridePayment($payment, 'paid', 'Paid Addons $350', $this->owner);
        // Duplicate verification must be idempotent (never double limits)
        $billingService->manualOverridePayment($payment, 'paid', 'Duplicate Paid', $this->owner);

        $tenantAfter = DB::table('tenants')->find($this->tenant->id);
        $this->assertSame(12, (int) $tenantAfter->max_outlets);
        $this->assertSame(60, (int) $tenantAfter->max_users);
        $this->assertSame(25, (int) $tenantAfter->max_registers);

        // 5. Usage endpoint returns base + addons breakdown
        $this->getJson('/api/v1/billing/usage')
            ->assertOk()
            ->assertJsonPath('data.base_outlets', 10)
            ->assertJsonPath('data.addon_outlets', 2)
            ->assertJsonPath('data.max_outlets', 12)
            ->assertJsonPath('data.base_staff', 50)
            ->assertJsonPath('data.addon_staff', 10)
            ->assertJsonPath('data.max_staff', 60)
            ->assertJsonPath('data.base_registers', 20)
            ->assertJsonPath('data.addon_registers', 5)
            ->assertJsonPath('data.max_registers', 25);

        // 6. Schedule add-on cancellation at period end (keeps quota until expiration)
        $firstAddonUuid = $checkoutRes->json('data.addons.0.uuid');
        $this->postJson("/api/v1/billing/addons/{$firstAddonUuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.cancel_at_period_end', true);

        // 7. Parent subscription cancelled immediately -> disables associated add-ons & restores default free tier (1/2/1)
        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/super-admin/billing/subscriptions/{$subUuid}/cancel", [
            'mode' => 'immediate',
            'reason' => 'admin_test',
            'confirm' => true,
        ])->assertOk();

        $tenantReset = DB::table('tenants')->find($this->tenant->id);
        $this->assertSame(1, (int) $tenantReset->max_outlets);
        $this->assertSame(2, (int) $tenantReset->max_users);
        $this->assertSame(1, (int) $tenantReset->max_registers);
    }

    public function test_super_admin_can_create_update_and_toggle_addons(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $create = $this->postJson('/api/v1/super-admin/billing/addons', [
            'name' => 'Staff Pack (+5)',
            'code' => 'addon_staff_pack_5',
            'resource_type' => 'staff',
            'units_per_quantity' => 5,
            'monthly_price' => 4.50,
            'annual_price' => 45.00,
            'currency' => 'USD',
        ])->assertStatus(201);

        $uuid = $create->json('data.uuid');

        $this->putJson("/api/v1/super-admin/billing/addons/{$uuid}", [
            'name' => 'Staff Pack (+5 Pro)',
            'code' => 'addon_staff_pack_5',
            'resource_type' => 'staff',
            'units_per_quantity' => 5,
            'monthly_price' => 4.00,
            'annual_price' => 40.00,
            'currency' => 'USD',
        ])->assertOk()->assertJsonPath('data.annual_price', '40.00');

        $this->patchJson("/api/v1/super-admin/billing/addons/{$uuid}/status", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
    }
}

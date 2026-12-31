<?php

namespace Tests\Feature\Billing;

use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Organization\Tenant;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class FamilyProrationAndPlanChangeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private PaymentProviderAccount $provider;

    private int $starterFamilyId;

    private int $businessFamilyId;

    private int $posPlanId;

    private int $inventoryPlanId;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-31 09:00:00', 'UTC'));

        $this->tenant = Tenant::create([
            'name' => 'Sok Retail',
            'slug' => 'sok-retail',
            'status' => 'active',
        ]);

        $this->owner = User::create([
            'name' => 'Sok Owner',
            'email' => 'sok@retail.test',
            'password' => Hash::make('Password123!'),
            'role' => 'organization',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);

        $this->provider = PaymentProviderAccount::create([
            'uuid' => (string) Str::uuid(),
            'provider' => 'bakong_khqr',
            'name' => 'Sandbox KHQR',
            'environment' => 'sandbox',
            'merchant_id' => 'M-SOK-001',
            'api_base_url' => 'https://sandbox.bakong.nbc.gov.kh',
            'api_key_encrypted' => 'sandbox_key_123',
            'webhook_secret_encrypted' => 'test_secret_123',
            'is_active' => true,
        ]);

        foreach (['pos-management' => 'POS Management', 'inventory-suite' => 'Inventory'] as $modId => $modName) {
            DB::table('platform_modules')->updateOrInsert(
                ['id' => $modId],
                [
                    'name' => $modName,
                    'description' => $modName,
                    'category' => 'operations',
                    'icon' => $modId,
                    'href' => '/'.$modId,
                    'is_active' => true,
                    'is_core' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        $this->starterFamilyId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Starter Family',
            'slug' => 'starter-family',
            'plan_type' => 'family',
            'billing_cycle' => 'monthly',
            'currency' => 'USD',
            'price' => 19.00,
            'grace_period_days' => 14,
            'max_outlets' => 1,
            'max_registers' => 2,
            'max_users' => 5,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->businessFamilyId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Business Family',
            'slug' => 'business-family',
            'plan_type' => 'family',
            'billing_cycle' => 'monthly',
            'currency' => 'USD',
            'price' => 39.00,
            'grace_period_days' => 14,
            'max_outlets' => 8,
            'max_registers' => 12,
            'max_users' => 50,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->posPlanId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'POS Plan',
            'slug' => 'pos-plan',
            'plan_type' => 'module',
            'billing_cycle' => 'monthly',
            'currency' => 'USD',
            'price' => 5.00,
            'grace_period_days' => 14,
            'max_outlets' => 1,
            'max_registers' => 2,
            'max_users' => 5,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subscription_plan_modules')->insert([
            'plan_id' => $this->posPlanId,
            'module_id' => 'pos-management',
        ]);

        $this->inventoryPlanId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Inventory Plan',
            'slug' => 'inventory-plan',
            'plan_type' => 'module',
            'billing_cycle' => 'monthly',
            'currency' => 'USD',
            'price' => 5.00,
            'grace_period_days' => 14,
            'max_outlets' => 1,
            'max_registers' => 2,
            'max_users' => 5,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subscription_plan_modules')->insert([
            'plan_id' => $this->inventoryPlanId,
            'module_id' => 'inventory-suite',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_immediate_family_upgrade_applies_proration_credit_and_grants_one_year_not_two(): void
    {
        $service = app(PlatformSubscriptionPaymentService::class);

        // 1. Purchase Starter Family Annual ($190) on Dec 31, 2026
        $starterCheckout = $service->initiateCheckout(
            $this->tenant,
            $this->starterFamilyId,
            $this->provider,
            $this->owner->id,
            null,
            'annual'
        );
        $this->assertEquals(190.00, (float) $starterCheckout['payment']->expected_amount);

        $service->manualOverridePayment($starterCheckout['payment'], 'paid', 'Verified Starter $190', $this->owner);

        // 2. Immediately upgrade to Business Family Annual ($390) on Dec 31, 2026
        $upgradeCheckout = $service->initiateCheckout(
            $this->tenant,
            $this->businessFamilyId,
            $this->provider,
            $this->owner->id,
            null,
            'annual'
        );

        // Must charge $200 ($390 - $190 unused Starter credit), NOT $390
        $this->assertSame('upgrade', $upgradeCheckout['change_type']);
        $this->assertEquals(190.00, (float) $upgradeCheckout['proration_credit']);
        $this->assertEquals(200.00, (float) $upgradeCheckout['payment']->expected_amount);

        // Pending payment must NOT activate Business Family yet
        $starterSub = DB::table('tenant_subscriptions')->find($starterCheckout['tenant_subscription_id']);
        $businessSubPending = DB::table('tenant_subscriptions')->find($upgradeCheckout['tenant_subscription_id']);
        $this->assertSame('active', $starterSub->status);
        $this->assertSame('pending', $businessSubPending->status);

        // 3. Verify payment -> Business Family active for 12 months (Dec 31, 2027), Starter cancelled
        $service->manualOverridePayment($upgradeCheckout['payment'], 'paid', 'Verified Upgrade $200', $this->owner);
        // Duplicate payment notification must be ignored (no second extension)
        $service->manualOverridePayment($upgradeCheckout['payment'], 'paid', 'Duplicate notification', $this->owner);

        $starterAfter = DB::table('tenant_subscriptions')->find($starterCheckout['tenant_subscription_id']);
        $businessAfter = DB::table('tenant_subscriptions')->find($upgradeCheckout['tenant_subscription_id']);

        $this->assertSame('cancelled', $starterAfter->status);
        $this->assertSame('active', $businessAfter->status);
        $this->assertSame('2027-12-31 09:00:00', Carbon::parse($businessAfter->expires_at)->utc()->format('Y-m-d H:i:s'));

        // Tenant quotas updated to Business Family
        $tenantAfter = DB::table('tenants')->find($this->tenant->id);
        $this->assertSame(8, (int) $tenantAfter->max_outlets);
        $this->assertSame(50, (int) $tenantAfter->max_users);
    }

    public function test_downgrade_from_business_to_starter_is_scheduled_at_expiration(): void
    {
        $service = app(PlatformSubscriptionPaymentService::class);

        // 1. Purchase Business Family Annual ($390) -> expires 2027-12-31
        $businessCheckout = $service->initiateCheckout(
            $this->tenant,
            $this->businessFamilyId,
            $this->provider,
            $this->owner->id,
            null,
            'annual'
        );
        $service->manualOverridePayment($businessCheckout['payment'], 'paid', 'Verified Business $390', $this->owner);

        // 2. Downgrade to Starter Family Annual ($190) -> scheduled for 2027-12-31
        $downgradeCheckout = $service->initiateCheckout(
            $this->tenant,
            $this->starterFamilyId,
            $this->provider,
            $this->owner->id,
            null,
            'annual'
        );

        $this->assertSame('downgrade', $downgradeCheckout['change_type']);
        $this->assertEquals(0.00, (float) $downgradeCheckout['proration_credit']);
        $this->assertEquals(190.00, (float) $downgradeCheckout['payment']->expected_amount);

        $service->manualOverridePayment($downgradeCheckout['payment'], 'paid', 'Verified Scheduled Downgrade', $this->owner);

        // Business Family MUST remain active until 2027-12-31
        $businessAfter = DB::table('tenant_subscriptions')->find($businessCheckout['tenant_subscription_id']);
        $starterAfter = DB::table('tenant_subscriptions')->find($downgradeCheckout['tenant_subscription_id']);

        $this->assertSame('active', $businessAfter->status);
        $this->assertSame('2027-12-31 09:00:00', Carbon::parse($businessAfter->expires_at)->utc()->format('Y-m-d H:i:s'));

        // Starter Family scheduled to start 2027-12-31 and expire 2028-12-31
        $this->assertSame('active', $starterAfter->status);
        $this->assertSame('2027-12-31 09:00:00', Carbon::parse($starterAfter->starts_at)->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2028-12-31 09:00:00', Carbon::parse($starterAfter->expires_at)->utc()->format('Y-m-d H:i:s'));
    }

    public function test_same_plan_purchased_twice_extends_expiration_and_different_modules_activate_independently(): void
    {
        $service = app(PlatformSubscriptionPaymentService::class);

        // Annual renewal twice -> 2 years total (2028-12-31)
        $first = $service->initiateCheckout($this->tenant, $this->starterFamilyId, $this->provider, $this->owner->id, null, 'annual');
        $service->manualOverridePayment($first['payment'], 'paid', 'Year 1', $this->owner);

        $second = $service->initiateCheckout($this->tenant, $this->starterFamilyId, $this->provider, $this->owner->id, null, 'annual');
        $this->assertSame('renewal', $second['change_type']);
        $this->assertSame($first['tenant_subscription_id'], $second['tenant_subscription_id']);
        $service->manualOverridePayment($second['payment'], 'paid', 'Year 2', $this->owner);

        $sub = DB::table('tenant_subscriptions')->find($first['tenant_subscription_id']);
        $this->assertSame('2028-12-31 09:00:00', Carbon::parse($sub->expires_at)->utc()->format('Y-m-d H:i:s'));

        // Separate tenant buys POS + Inventory independently
        $tenant2 = Tenant::create(['name' => 'Independent Mod Shop', 'slug' => 'ind-mod-shop', 'status' => 'active']);
        $pos = $service->initiateCheckout($tenant2, $this->posPlanId, $this->provider, $this->owner->id, null, 'monthly', 'pos-management');
        $service->manualOverridePayment($pos['payment'], 'paid', 'POS paid', $this->owner);

        $inv = $service->initiateCheckout($tenant2, $this->inventoryPlanId, $this->provider, $this->owner->id, null, 'monthly', 'inventory-suite');
        $service->manualOverridePayment($inv['payment'], 'paid', 'Inventory paid', $this->owner);

        $this->assertNotSame($pos['tenant_subscription_id'], $inv['tenant_subscription_id']);
        $this->assertSame('active', DB::table('tenant_subscriptions')->find($pos['tenant_subscription_id'])->status);
        $this->assertSame('active', DB::table('tenant_subscriptions')->find($inv['tenant_subscription_id'])->status);
    }
}

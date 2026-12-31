<?php

namespace Tests\Feature\Billing;

use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Billing\SubscriptionBillingEvent;
use App\Models\Organization\Tenant;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use App\Services\ModuleEntitlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionCancellationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private User $cashier;

    private PaymentProviderAccount $provider;

    private int $businessFamilyId;

    private int $posPlanId;

    private int $inventoryPlanId;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-31 09:00:00', 'UTC'));

        $this->tenant = Tenant::create([
            'name' => 'Sok Enterprise',
            'slug' => 'sok-enterprise',
            'status' => 'active',
        ]);

        $this->owner = User::create([
            'name' => 'Sok Owner',
            'email' => 'owner@sok.test',
            'password' => Hash::make('Password123!'),
            'role' => 'organization',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);

        $this->cashier = User::create([
            'name' => 'Sok Cashier',
            'email' => 'cashier@sok.test',
            'password' => Hash::make('Password123!'),
            'role' => 'cashier',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);

        $this->provider = PaymentProviderAccount::create([
            'uuid' => (string) Str::uuid(),
            'provider' => 'bakong_khqr',
            'name' => 'Sandbox KHQR',
            'environment' => 'sandbox',
            'merchant_id' => 'M-SOK-CANCEL',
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
            'max_outlets' => 2,
            'max_registers' => 4,
            'max_users' => 10,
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
            'max_outlets' => 2,
            'max_registers' => 4,
            'max_users' => 10,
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

    public function test_cancel_schedule_access_before_and_after_expiry_skip_grace_and_resubscribe(): void
    {
        $service = app(PlatformSubscriptionPaymentService::class);
        $entitlements = app(ModuleEntitlementService::class);

        // Purchase Business Family Annual ($390) -> expires 2027-12-31 09:00:00
        $checkout = $service->initiateCheckout($this->tenant, $this->businessFamilyId, $this->provider, $this->owner->id, null, 'annual');
        $service->manualOverridePayment($checkout['payment'], 'paid', 'Paid Business Family', $this->owner);
        $sub = DB::table('tenant_subscriptions')->find($checkout['tenant_subscription_id']);

        Sanctum::actingAs($this->owner);

        // TC-01: Cancel active subscription -> scheduled at period end
        $cancelRes = $this->postJson("/api/v1/billing/subscriptions/{$sub->uuid}/cancel", [
            'reason' => 'too_expensive',
            'feedback' => 'Reducing costs next year.',
            'confirm' => true,
        ]);
        $cancelRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.cancel_at_period_end', true)
            ->assertJsonPath('data.available_actions.can_resume', true)
            ->assertJsonPath('data.available_actions.can_cancel', false);

        // TC-06: Duplicate cancellation is idempotent (no duplicate billing event)
        $dupRes = $this->postJson("/api/v1/billing/subscriptions/{$sub->uuid}/cancel", [
            'reason' => 'too_expensive',
            'confirm' => true,
        ]);
        $dupRes->assertOk();
        $this->assertSame(
            1,
            SubscriptionBillingEvent::where('tenant_subscription_id', $sub->id)
                ->where('event_type', 'subscription_cancel_requested')
                ->count()
        );

        // TC-13: Renewing while cancel_at_period_end=true is rejected
        $renewConflict = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $this->businessFamilyId,
            'provider_account_id' => $this->provider->id,
            'billing_cycle' => 'annual',
        ]);
        $renewConflict->assertStatus(422);

        // TC-02: Access before expiration remains allowed
        $this->assertTrue($entitlements->checkAccess('pos-management', $this->tenant->id)['allowed']);

        // TC-04: Undo cancellation restores normal active subscription
        $resumeRes = $this->postJson("/api/v1/billing/subscriptions/{$sub->uuid}/resume");
        $resumeRes->assertOk()
            ->assertJsonPath('data.cancel_at_period_end', false)
            ->assertJsonPath('data.available_actions.can_cancel', true);

        $this->assertSame(
            1,
            SubscriptionBillingEvent::where('tenant_subscription_id', $sub->id)
                ->where('event_type', 'subscription_cancel_reversed')
                ->count()
        );

        // Re-schedule cancellation for expiration test
        $this->postJson("/api/v1/billing/subscriptions/{$sub->uuid}/cancel", [
            'reason' => 'no_longer_needed',
            'confirm' => true,
        ])->assertOk();

        // TC-03: Even BEFORE scheduler runs, once expires_at arrives, access stops immediately (no 14-day grace!)
        Carbon::setTestNow(Carbon::parse('2027-12-31 09:00:01', 'UTC'));
        $this->assertFalse($entitlements->checkAccess('pos-management', $this->tenant->id)['allowed']);

        // TC-10 & TC-11: Scheduler finalizes cancellation, skips grace, invalidates cache, preserves receipts & tenant data
        $reconcile = $service->reconcilePendingAndExpired(14);
        $this->assertSame(1, $reconcile['cancelled']);
        $this->assertSame(0, $reconcile['past_due']);

        $cancelledSub = DB::table('tenant_subscriptions')->find($sub->id);
        $this->assertSame('cancelled', $cancelledSub->status);
        $this->assertFalse((bool) $cancelledSub->cancel_at_period_end);
        $this->assertNotNull($cancelledSub->cancelled_at);
        $this->assertNull($cancelledSub->grace_period_ends_at);

        // TC-09 & TC-15: Payment receipts & tenant business data preserved
        $this->assertDatabaseHas('subscription_payments', ['id' => $checkout['payment']->id, 'status' => 'paid']);
        $this->assertDatabaseHas('tenants', ['id' => $this->tenant->id, 'name' => 'Sok Enterprise']);
        $this->assertDatabaseHas('users', ['id' => $this->owner->id]);

        // TC-12: Resubscribe after cancellation activates on verified payment & logs subscription_resubscribed
        $resubCheckout = $service->initiateCheckout($this->tenant, $this->businessFamilyId, $this->provider, $this->owner->id, null, 'annual');
        $service->manualOverridePayment($resubCheckout['payment'], 'paid', 'Resubscribed', $this->owner);

        $this->assertTrue($entitlements->checkAccess('pos-management', $this->tenant->id)['allowed']);
        $this->assertSame(
            1,
            SubscriptionBillingEvent::where('tenant_subscription_id', $resubCheckout['tenant_subscription_id'])
                ->where('event_type', 'subscription_resubscribed')
                ->count()
        );
    }

    public function test_independent_module_cancellation_preserves_other_modules_and_enforces_security(): void
    {
        $service = app(PlatformSubscriptionPaymentService::class);
        $entitlements = app(ModuleEntitlementService::class);

        // Buy POS and Inventory independently
        $pos = $service->initiateCheckout($this->tenant, $this->posPlanId, $this->provider, $this->owner->id, null, 'monthly', 'pos-management');
        $service->manualOverridePayment($pos['payment'], 'paid', 'POS Paid', $this->owner);

        $inv = $service->initiateCheckout($this->tenant, $this->inventoryPlanId, $this->provider, $this->owner->id, null, 'monthly', 'inventory-suite');
        $service->manualOverridePayment($inv['payment'], 'paid', 'Inv Paid', $this->owner);

        $posSub = DB::table('tenant_subscriptions')->find($pos['tenant_subscription_id']);

        // TC-14: Unauthorized employee (cashier) cannot cancel subscription
        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/v1/billing/subscriptions/{$posSub->uuid}/cancel", [
            'reason' => 'other',
            'confirm' => true,
        ])->assertStatus(403);

        // TC-05: Another tenant cannot cancel this tenant's subscription
        $otherTenant = Tenant::create(['name' => 'Other Org', 'slug' => 'other-org', 'status' => 'active']);
        $otherOwner = User::create([
            'name' => 'Other Owner',
            'email' => 'owner@other.test',
            'password' => Hash::make('Password123!'),
            'role' => 'organization',
            'tenant_id' => $otherTenant->id,
            'is_active' => true,
        ]);
        Sanctum::actingAs($otherOwner);
        $this->postJson("/api/v1/billing/subscriptions/{$posSub->uuid}/cancel", [
            'reason' => 'other',
            'confirm' => true,
        ])->assertStatus(404);

        // TC-13 (pending payment conflict): Pending renewal prevents conflicting cancellation
        $pendingRenewal = $service->initiateCheckout($this->tenant, $this->posPlanId, $this->provider, $this->owner->id, null, 'monthly', 'pos-management');
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/billing/subscriptions/{$posSub->uuid}/cancel", [
            'reason' => 'no_longer_needed',
            'confirm' => true,
        ])->assertStatus(422);

        // Expire the pending payment, then cancel POS only
        DB::table('subscription_payments')->where('id', $pendingRenewal['payment']->id)->update(['status' => 'expired']);
        $this->postJson("/api/v1/billing/subscriptions/{$posSub->uuid}/cancel", [
            'reason' => 'no_longer_needed',
            'confirm' => true,
        ])->assertOk();

        // Advance past POS expiration (keep Inventory active by extending Inventory expiry by 1 month)
        DB::table('tenant_subscriptions')->where('id', $inv['tenant_subscription_id'])->update([
            'expires_at' => Carbon::parse('2027-02-28 09:00:00', 'UTC'),
        ]);
        Carbon::setTestNow(Carbon::parse('2027-02-01 09:00:00', 'UTC'));
        $service->reconcilePendingAndExpired(14);

        // TC-08: POS is cancelled & denied; Inventory remains active & allowed
        $this->assertFalse($entitlements->checkAccess('pos-management', $this->tenant->id)['allowed']);
        $this->assertTrue($entitlements->checkAccess('inventory-suite', $this->tenant->id)['allowed']);
    }

    public function test_super_admin_immediate_cancellation_restores_default_plan_quotas_and_revokes_modules(): void
    {
        $service = app(PlatformSubscriptionPaymentService::class);
        $entitlements = app(ModuleEntitlementService::class);

        // Seed dynamic free tier in client_tiers
        DB::table('client_tiers')->updateOrInsert(
            ['code' => 'free'],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Free',
                'default_max_outlets' => 1,
                'default_max_users' => 1,
                'default_max_registers' => 0,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $superAdmin = User::create([
            'name' => 'Platform Super Admin',
            'email' => 'super@cancel.test',
            'password' => Hash::make('Password123!'),
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);

        // Purchase Business Family Annual ($390, quotas 8/50/12)
        $checkout = $service->initiateCheckout($this->tenant, $this->businessFamilyId, $this->provider, $this->owner->id, null, 'annual');
        $service->manualOverridePayment($checkout['payment'], 'paid', 'Paid Business Family', $this->owner);
        $sub = DB::table('tenant_subscriptions')->find($checkout['tenant_subscription_id']);

        $this->assertTrue($entitlements->checkAccess('pos-management', $this->tenant->id)['allowed']);

        // Regular organization owner is forbidden from Super Admin immediate cancellation endpoint
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/super-admin/billing/subscriptions/{$sub->uuid}/cancel", [
            'mode' => 'immediate',
            'reason' => 'admin_test',
            'confirm' => true,
        ])->assertStatus(403);

        // Super Admin lists cancellations and executes Cancel Immediately
        Sanctum::actingAs($superAdmin);
        $this->getJson('/api/v1/super-admin/billing/cancellations')
            ->assertOk()
            ->assertJsonPath('data.0.uuid', $sub->uuid);

        $res = $this->postJson("/api/v1/super-admin/billing/subscriptions/{$sub->uuid}/cancel", [
            'mode' => 'immediate',
            'reason' => 'customer_requested_immediate_stop',
            'feedback' => 'Restoring to default free plan immediately.',
            'confirm' => true,
        ]);

        $res->assertOk()
            ->assertJsonPath('data.subscription.status', 'cancelled')
            ->assertJsonPath('data.quotas.max_outlets', 1)
            ->assertJsonPath('data.quotas.max_users', 1)
            ->assertJsonPath('data.quotas.max_registers', 0);

        // All paid modules revoked immediately, default quotas restored in DB, no new trial granted, receipts preserved
        $this->assertFalse($entitlements->checkAccess('pos-management', $this->tenant->id)['allowed']);
        $tenantAfter = DB::table('tenants')->find($this->tenant->id);
        $this->assertSame(1, (int) $tenantAfter->max_outlets);
        $this->assertSame(1, (int) $tenantAfter->max_users);
        $this->assertSame(0, (int) $tenantAfter->max_registers);
        $this->assertNull($tenantAfter->trial_ends_at);
        $this->assertDatabaseHas('subscription_payments', ['id' => $checkout['payment']->id, 'status' => 'paid']);
    }
}

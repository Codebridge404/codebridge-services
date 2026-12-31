<?php

namespace Tests\Feature\Billing;

use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Organization\Tenant;
use App\Models\System\PlatformDeliveryLog;
use App\Services\Billing\PlatformBillingReminderService;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use App\Services\ModuleEntitlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonthlySubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private string $webhookSecret = 'monthly_sub_webhook_secret_2026';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedPlatformModules(): void
    {
        $now = now();
        $modules = [
            ['id' => 'pos', 'name' => 'POS', 'category' => 'operations', 'description' => 'POS', 'icon' => 'pos', 'href' => '/pos', 'is_core' => false, 'is_active' => true],
            ['id' => 'hrm', 'name' => 'HRM', 'category' => 'operations', 'description' => 'HRM', 'icon' => 'hrm', 'href' => '/hrm', 'is_core' => false, 'is_active' => true],
            ['id' => 'crm', 'name' => 'CRM', 'category' => 'growth', 'description' => 'CRM', 'icon' => 'crm', 'href' => '/crm', 'is_core' => false, 'is_active' => true],
            ['id' => 'core_settings', 'name' => 'Core Settings', 'category' => 'core', 'description' => 'Core', 'icon' => 'settings', 'href' => '/settings', 'is_core' => true, 'is_active' => true],
        ];

        foreach ($modules as $mod) {
            DB::table('platform_modules')->updateOrInsert(
                ['id' => $mod['id']],
                array_merge($mod, ['created_at' => $now, 'updated_at' => $now])
            );
        }
    }

    private function createProvider(): PaymentProviderAccount
    {
        return PaymentProviderAccount::create([
            'name' => 'Bakong Test',
            'provider' => 'bakong_khqr',
            'merchant_id' => 'MERCHANT_KH_01',
            'environment' => 'sandbox',
            'api_base_url' => 'https://bakong.test',
            'api_key_encrypted' => Crypt::encryptString($this->webhookSecret),
            'is_active' => true,
        ]);
    }

    private function createTenantWithOwner(string $slug = 'shop-one', string $tier = 'free_personal'): array
    {
        $tenant = Tenant::create([
            'name' => 'Shop '.strtoupper($slug),
            'slug' => $slug.'-'.Str::lower(Str::random(4)),
            'status' => 'active',
            'client_tier' => $tier,
        ]);

        $owner = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'organization',
            'is_active' => true,
        ]);

        DB::table('tenant_users')->insertOrIgnore([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$tenant, $owner];
    }

    private function createModulePlan(array $allowedModules = ['pos', 'hrm'], float $price = 15.00, int $graceDays = 14): int
    {
        $planId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Single Module Monthly',
            'slug' => 'single-module-'.Str::lower(Str::random(6)),
            'price' => $price,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'plan_type' => 'module',
            'grace_period_days' => $graceDays,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($allowedModules as $mod) {
            DB::table('subscription_plan_modules')->insert([
                'plan_id' => $planId,
                'module_id' => $mod,
            ]);
        }

        return $planId;
    }

    private function createFamilyPlan(float $price = 49.00, int $graceDays = 14): int
    {
        return DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Family All-Access Monthly',
            'slug' => 'family-monthly-'.Str::lower(Str::random(6)),
            'price' => $price,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'plan_type' => 'family',
            'grace_period_days' => $graceDays,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function sendSignedPaidWebhook(PaymentProviderAccount $provider, string $merchantRef, float $amount, string $currency = 'USD', ?string $eventId = null): array
    {
        $payload = [
            'event_id' => $eventId ?? 'evt_'.Str::random(12),
            'event_type' => 'payment.succeeded',
            'merchant_id' => $provider->merchant_id,
            'merchant_reference' => $merchantRef,
            'tran_id' => 'TXN_'.Str::random(10),
            'status' => 'paid',
            'paid_amount' => number_format($amount, 2, '.', ''),
            'paid_currency' => $currency,
        ];

        $raw = (string) json_encode($payload);
        $sig = 'sha256='.hash_hmac('sha256', $raw, $this->webhookSecret);

        $response = $this->withHeaders(['X-Signature' => $sig])
            ->postJson("/api/v1/billing/webhooks/{$provider->uuid}", $payload);

        return [$response, $payload];
    }

    public function test_shared_cache_is_a_flat_list_and_expires_at_the_grace_deadline(): void
    {
        config(['cache.stores.revocation.enabled' => true]);
        $this->seedPlatformModules();
        [$tenant] = $this->createTenantWithOwner();
        $this->freezeSecond();
        $deadline = now()->addSeconds(5);
        $id = DB::table('tenant_subscriptions')->insertGetId([
            'tenant_id' => $tenant->id, 'status' => 'past_due', 'plan_type' => 'module',
            'expires_at' => now()->subDays(14)->addSeconds(5), 'grace_period_ends_at' => $deadline,
        ]);
        DB::table('subscription_entitlements')->insert(['tenant_subscription_id' => $id, 'module_id' => 'pos']);
        $service = app(ModuleEntitlementService::class);
        $key = ModuleEntitlementService::TENANT_CACHE_PREFIX.$tenant->id;
        $shared = Cache::store('revocation');

        $this->assertSame(['pos'], $service->getEnabledModulesForTenant($tenant->id));
        $this->assertSame(['pos'], $shared->get($key));
        $this->travelTo($deadline->copy()->subSecond());
        $this->assertSame(['pos'], $shared->get($key));
        $this->travelTo($deadline);
        $this->assertNull($shared->get($key));
        $this->assertSame([], $service->getEnabledModulesForTenant($tenant->id));
        $this->assertSame([], $shared->get($key));
        $service->invalidateTenantCache($tenant->id);
        $this->assertNull($shared->get($key));
    }

    public function test_subscription_summary_keeps_latest_and_lists_only_current_tenant_contracts(): void
    {
        $this->seedPlatformModules();
        [$tenant, $owner] = $this->createTenantWithOwner();
        [$other] = $this->createTenantWithOwner();
        foreach (['active' => 'pos', 'past_due' => 'hrm', 'suspended' => 'crm'] as $status => $module) {
            $id = DB::table('tenant_subscriptions')->insertGetId([
                'tenant_id' => $tenant->id, 'plan_type' => 'module', 'status' => $status,
                'expires_at' => '2026-03-01 09:00:00', 'grace_period_ends_at' => '2026-03-15 09:00:00',
                'suspended_at' => $status === 'suspended' ? '2026-03-15 09:00:00' : null,
            ]);
            DB::table('subscription_entitlements')->insert(['tenant_subscription_id' => $id, 'module_id' => $module]);
            DB::table('tenant_modules')->insert(['tenant_id' => $tenant->id, 'module_id' => $module, 'is_active' => $status !== 'suspended']);
        }
        DB::table('tenant_subscriptions')->insert(['tenant_id' => $tenant->id, 'status' => 'pending', 'plan_type' => 'family']);
        $latest = DB::table('tenant_subscriptions')->insertGetId(['tenant_id' => $tenant->id, 'status' => 'cancelled']);
        DB::table('tenant_subscriptions')->insert(['tenant_id' => $other->id, 'status' => 'active']);

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/billing/subscription')->assertOk()
            ->assertJsonPath('data.subscription.id', $latest)
            ->assertJsonPath('data.usage.enabled_modules_count', 2)
            ->assertJsonCount(4, 'data.subscriptions')
            ->assertJsonPath('data.subscriptions.0.plan_type', 'family')
            ->assertJsonPath('data.subscriptions.1.suspended_at', '2026-03-15 09:00:00')
            ->assertJsonPath('data.subscriptions.2.module_ids', ['hrm'])
            ->assertJsonPath('data.subscriptions.2.grace_period_ends_at', '2026-03-15 09:00:00')
            ->assertJsonPath('data.subscriptions.3.module_ids', ['pos'])
            ->assertJsonPath('data.subscriptions.3.expires_at', '2026-03-01 09:00:00');
    }

    public function test_family_checkout_rejects_live_duplicates_only_for_the_same_tenant(): void
    {
        $this->freezeSecond();
        [, $owner] = $this->createTenantWithOwner();
        [$other] = $this->createTenantWithOwner();
        $provider = $this->createProvider();
        $plan = $this->createFamilyPlan();
        $payload = ['plan_id' => $plan, 'provider_account_id' => $provider->id];
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/billing/checkout', $payload)->assertCreated();
        $this->postJson('/api/v1/billing/checkout', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('tenant_subscriptions', 1);
        $this->assertDatabaseCount('subscription_payments', 1);
        app(PlatformSubscriptionPaymentService::class)->initiateCheckout($other, $plan, $provider);
        $this->travel(30)->minutes();
        $checkout = $this->postJson('/api/v1/billing/checkout', $payload)->assertCreated();
        [$response] = $this->sendSignedPaidWebhook($provider, $checkout->json('data.payment.merchant_reference'), 49);
        $response->assertOk();
        $this->postJson('/api/v1/billing/checkout', $payload)->assertCreated()
            ->assertJsonPath('data.tenant_subscription_id', $checkout->json('data.tenant_subscription_id'));
        $this->postJson('/api/v1/billing/checkout', $payload)->assertUnprocessable();
    }

    public function test_overdue_reminders_follow_grace_days_once_and_stop_at_cutoff(): void
    {
        $this->freezeSecond();
        [$tenant, $owner] = $this->createTenantWithOwner();
        $expiry = now();
        $plan = $this->createFamilyPlan();
        $id = DB::table('tenant_subscriptions')->insertGetId([
            'tenant_id' => $tenant->id, 'plan_id' => $plan, 'plan_type' => 'family',
            'status' => 'active', 'expires_at' => $expiry, 'grace_period_ends_at' => $expiry->copy()->addDays(14),
        ]);
        $service = app(PlatformBillingReminderService::class);
        for ($day = 1; $day <= 14; $day++) {
            $this->travelTo($expiry->copy()->addDays($day - 1)->addHour());
            $this->artisan('billing:reconcile-subscriptions')->assertSuccessful();
            $this->assertSame(0, $service->sendUpcoming());
            $expected = count(array_filter([1, 7, 12, 14], fn ($d) => $d <= $day));
            $this->assertDatabaseCount('user_notifications', $expected);
        }
        $last = PlatformDeliveryLog::where('source_id', $id)->latest('id')->firstOrFail();
        $this->assertSame('billing.subscription_overdue', $last->event_type);
        $last->update(['status' => 'failed']);
        $this->travelTo($expiry->copy()->addDays(14));
        $this->assertNull($service->retry($last->id, $owner->id));
        $this->assertSame(0, $service->sendUpcoming());
    }

    public function test_overdue_reminders_can_be_disabled_and_stop_on_payment_during_grace(): void
    {
        $this->freezeSecond();
        [$tenant, $owner] = $this->createTenantWithOwner();
        $plan = $this->createFamilyPlan(graceDays: 7);
        $id = DB::table('tenant_subscriptions')->insertGetId([
            'tenant_id' => $tenant->id, 'plan_id' => $plan, 'plan_type' => 'family',
            'status' => 'past_due', 'expires_at' => now()->subHour(), 'grace_period_ends_at' => now()->addDays(7)->subHour(),
        ]);
        $service = app(PlatformBillingReminderService::class);
        config(['billing.overdue_reminders' => false]);
        $this->assertSame(0, $service->sendUpcoming());
        config(['billing.overdue_reminders' => true]);
        $this->assertSame(1, $service->sendUpcoming());
        $last = PlatformDeliveryLog::where('source_id', $id)->firstOrFail();
        $last->update(['status' => 'failed']);

        $provider = $this->createProvider();
        $checkout = app(PlatformSubscriptionPaymentService::class)->initiateCheckout($tenant, $plan, $provider);
        [$response] = $this->sendSignedPaidWebhook($provider, $checkout['payment']->merchant_reference, 49);
        $response->assertOk();
        $this->assertDatabaseHas('tenant_subscriptions', [
            'id' => $id, 'status' => 'active', 'grace_period_ends_at' => now()->addMonthNoOverflow()->addDays(7),
        ]);
        $this->assertNull($service->retry($last->id, $owner->id));
        $this->travel(6)->days();
        $this->assertSame(0, $service->sendUpcoming());
    }

    public function test_pending_first_payment_grants_nothing(): void
    {
        $this->seedPlatformModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantWithOwner('pending-only');
        $modulePlanId = $this->createModulePlan(['pos', 'hrm']);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();

        $entitlement = app(ModuleEntitlementService::class);
        $check = $entitlement->checkAccess('pos', $tenant->id, $owner);
        $this->assertFalse($check['allowed']);
        $this->assertSame(403, $check['status']);
        $this->assertSame('MODULE_NOT_SUBSCRIBED', $check['code']);
    }

    public function test_independent_module_purchases_early_renewal_exact_grace_cutoff_late_restore_and_replay(): void
    {
        $this->seedPlatformModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantWithOwner('pos-hrm-shop');
        $modulePlanId = $this->createModulePlan(['pos', 'hrm'], 15.00, 14);
        $entitlement = app(ModuleEntitlementService::class);

        Sanctum::actingAs($owner);

        // 1. Buy HRM on Feb 1 09:00 UTC -> expires March 1 09:00 UTC, grace ends March 15 09:00 UTC
        Carbon::setTestNow(Carbon::parse('2026-02-01 09:00:00', 'UTC'));
        $hrmCheckout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'hrm',
        ])->assertCreated();
        $hrmSubId = $hrmCheckout->json('data.tenant_subscription_id');
        [$res] = $this->sendSignedPaidWebhook($provider, $hrmCheckout->json('data.payment.merchant_reference'), 15.00);
        $res->assertOk();

        // 2. Buy POS on Feb 10 09:00 UTC -> expires March 10 09:00 UTC (independent of HRM!)
        Carbon::setTestNow(Carbon::parse('2026-02-10 09:00:00', 'UTC'));
        $posCheckout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $posSubId = $posCheckout->json('data.tenant_subscription_id');
        [$res] = $this->sendSignedPaidWebhook($provider, $posCheckout->json('data.payment.merchant_reference'), 15.00);
        $res->assertOk();

        $this->assertNotSame($hrmSubId, $posSubId);
        $this->assertSame('active', DB::table('tenant_subscriptions')->where('id', $hrmSubId)->value('status'));
        $this->assertSame('active', DB::table('tenant_subscriptions')->where('id', $posSubId)->value('status'));
        $this->assertSame('2026-03-01 09:00:00', DB::table('tenant_subscriptions')->where('id', $hrmSubId)->value('expires_at'));
        $this->assertSame('2026-03-15 09:00:00', DB::table('tenant_subscriptions')->where('id', $hrmSubId)->value('grace_period_ends_at'));
        $this->assertSame('2026-03-10 09:00:00', DB::table('tenant_subscriptions')->where('id', $posSubId)->value('expires_at'));

        $this->assertTrue($entitlement->checkAccess('hrm', $tenant->id, $owner)['allowed']);
        $this->assertTrue($entitlement->checkAccess('pos', $tenant->id, $owner)['allowed']);

        // 3. Renew POS early on Feb 25 -> only POS gains one month (to April 10), HRM stays March 1
        Carbon::setTestNow(Carbon::parse('2026-02-25 09:00:00', 'UTC'));
        $posRenew = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $this->assertSame($posSubId, $posRenew->json('data.tenant_subscription_id'));
        [$res] = $this->sendSignedPaidWebhook($provider, $posRenew->json('data.payment.merchant_reference'), 15.00);
        $res->assertOk();

        $this->assertSame('2026-04-10 09:00:00', DB::table('tenant_subscriptions')->where('id', $posSubId)->value('expires_at'));
        $this->assertSame('2026-03-01 09:00:00', DB::table('tenant_subscriptions')->where('id', $hrmSubId)->value('expires_at'));

        // 4. At HRM expiry (March 1 09:00 UTC) and 1 second before grace deadline (March 15 08:59:59 UTC), HRM still works
        Carbon::setTestNow(Carbon::parse('2026-03-01 09:00:00', 'UTC'));
        $this->assertTrue($entitlement->checkAccess('hrm', $tenant->id, $owner)['allowed']);

        Carbon::setTestNow(Carbon::parse('2026-03-15 08:59:59', 'UTC'));
        $this->assertTrue($entitlement->checkAccess('hrm', $tenant->id, $owner)['allowed']); // Warms cache!

        // 5. At exact deadline (March 15 09:00:00 UTC), HRM is blocked (403) EVEN WITH warm cache & stopped scheduler!
        Carbon::setTestNow(Carbon::parse('2026-03-15 09:00:00', 'UTC'));
        $hrmBlocked = $entitlement->checkAccess('hrm', $tenant->id, $owner);
        $this->assertFalse($hrmBlocked['allowed']);
        $this->assertSame(403, $hrmBlocked['status']);
        $this->assertSame('MODULE_NOT_SUBSCRIBED', $hrmBlocked['code']);

        // POS and core/billing remain accessible
        $this->assertTrue($entitlement->checkAccess('pos', $tenant->id, $owner)['allowed']);
        $this->assertTrue($entitlement->checkAccess('core_settings', $tenant->id, $owner)['allowed']);

        // Reconciler suspends HRM (even though active -> suspended directly) while leaving POS active
        $this->artisan('billing:reconcile-subscriptions')->assertExitCode(0);
        $this->assertSame('suspended', DB::table('tenant_subscriptions')->where('id', $hrmSubId)->value('status'));
        $this->assertNotNull(DB::table('tenant_subscriptions')->where('id', $hrmSubId)->value('suspended_at'));
        $this->assertSame('active', DB::table('tenant_subscriptions')->where('id', $posSubId)->value('status'));

        // 6. Verified late payment on March 20 restores HRM starting from March 20 -> April 20; replay adds no extra month
        Carbon::setTestNow(Carbon::parse('2026-03-20 12:00:00', 'UTC'));
        $hrmLate = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'hrm',
        ])->assertCreated();
        $this->assertSame($hrmSubId, $hrmLate->json('data.tenant_subscription_id'));

        $lateRef = $hrmLate->json('data.payment.merchant_reference');
        [$res, $payload] = $this->sendSignedPaidWebhook($provider, $lateRef, 15.00, 'USD', 'evt_late_restore_1');
        $res->assertOk();

        $this->assertTrue($entitlement->checkAccess('hrm', $tenant->id, $owner)['allowed']);
        $this->assertSame('active', DB::table('tenant_subscriptions')->where('id', $hrmSubId)->value('status'));
        $this->assertNull(DB::table('tenant_subscriptions')->where('id', $hrmSubId)->value('suspended_at'));
        $this->assertSame('2026-04-20 12:00:00', DB::table('tenant_subscriptions')->where('id', $hrmSubId)->value('expires_at'));

        // Replay webhook with same event ID AND with a new event ID -> must NOT add extra month
        $this->sendSignedPaidWebhook($provider, $lateRef, 15.00, 'USD', 'evt_late_restore_1');
        $this->sendSignedPaidWebhook($provider, $lateRef, 15.00, 'USD', 'evt_late_restore_2');
        $this->assertSame('2026-04-20 12:00:00', DB::table('tenant_subscriptions')->where('id', $hrmSubId)->value('expires_at'));
    }

    public function test_family_covers_new_paid_module_respects_kill_switch_blocks_duplicate_module_and_preserves_other_coverage_on_suspension(): void
    {
        $this->seedPlatformModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantWithOwner('family-shop');
        $modulePlanId = $this->createModulePlan(['pos', 'hrm'], 15.00, 14);
        $familyPlanId = $this->createFamilyPlan(49.00, 14);
        $entitlement = app(ModuleEntitlementService::class);

        Sanctum::actingAs($owner);
        Carbon::setTestNow(Carbon::parse('2026-03-01 00:00:00', 'UTC'));

        // Buy POS individually (expires April 1)
        $posCheckout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $this->sendSignedPaidWebhook($provider, $posCheckout->json('data.payment.merchant_reference'), 15.00);

        // Buy Family plan (expires April 1, grace April 15)
        $familyCheckout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $familyPlanId,
            'provider_account_id' => $provider->id,
        ])->assertCreated();
        $familySubId = $familyCheckout->json('data.tenant_subscription_id');
        $this->sendSignedPaidWebhook($provider, $familyCheckout->json('data.payment.merchant_reference'), 49.00);

        // Family needs no subscription_entitlements rows
        $this->assertSame(0, DB::table('subscription_entitlements')->where('tenant_subscription_id', $familySubId)->count());

        // Duplicate individual module purchase is blocked while Family covers it
        $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'hrm',
        ])->assertStatus(422);

        // Newly added paid module is automatically covered by Family
        DB::table('platform_modules')->insert([
            'id' => 'inventory_pro',
            'name' => 'Inventory Pro',
            'category' => 'operations',
            'description' => 'New paid module',
            'icon' => 'box',
            'href' => '/inventory-pro',
            'is_core' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $entitlement->invalidateGlobalCache();
        $entitlement->invalidateTenantCache($tenant->id);

        $this->assertTrue($entitlement->checkAccess('inventory_pro', $tenant->id, $owner)['allowed']);

        // Globally disabled module stays off (503) even with Family
        DB::table('platform_modules')->where('id', 'crm')->update(['is_active' => false]);
        $entitlement->invalidateGlobalCache();
        $crmCheck = $entitlement->checkAccess('crm', $tenant->id, $owner);
        $this->assertFalse($crmCheck['allowed']);
        $this->assertSame(503, $crmCheck['status']);

        // Extend POS so it stays active when Family suspends on April 15
        DB::table('tenant_subscriptions')
            ->where('id', $posCheckout->json('data.tenant_subscription_id'))
            ->update([
                'expires_at' => '2026-05-01 00:00:00',
                'grace_period_ends_at' => '2026-05-15 00:00:00',
            ]);

        Carbon::setTestNow(Carbon::parse('2026-04-15 00:00:00', 'UTC'));
        $this->artisan('billing:reconcile-subscriptions')->assertExitCode(0);

        $this->assertSame('suspended', DB::table('tenant_subscriptions')->where('id', $familySubId)->value('status'));
        // Family-only modules are removed, but POS (covered by its own active subscription) remains allowed
        $this->assertFalse($entitlement->checkAccess('inventory_pro', $tenant->id, $owner)['allowed']);
        $this->assertFalse($entitlement->checkAccess('hrm', $tenant->id, $owner)['allowed']);
        $this->assertTrue($entitlement->checkAccess('pos', $tenant->id, $owner)['allowed']);
    }

    public function test_january_31_renewal_uses_add_month_no_overflow_for_non_leap_and_leap_years(): void
    {
        $this->seedPlatformModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantWithOwner('jan31-shop');
        $modulePlanId = $this->createModulePlan(['pos'], 15.00, 14);

        Sanctum::actingAs($owner);

        // Non-leap year: 2026-01-31 -> 2026-02-28
        Carbon::setTestNow(Carbon::parse('2026-01-31 10:00:00', 'UTC'));
        $c1 = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $this->sendSignedPaidWebhook($provider, $c1->json('data.payment.merchant_reference'), 15.00);
        $this->assertSame('2026-02-28 10:00:00', DB::table('tenant_subscriptions')->where('id', $c1->json('data.tenant_subscription_id'))->value('expires_at'));

        // Leap year: 2028-01-31 -> 2028-02-29
        [$tenantLeap, $ownerLeap] = $this->createTenantWithOwner('jan31-leap');
        Sanctum::actingAs($ownerLeap);
        Carbon::setTestNow(Carbon::parse('2028-01-31 10:00:00', 'UTC'));
        $c2 = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $this->sendSignedPaidWebhook($provider, $c2->json('data.payment.merchant_reference'), 15.00);
        $this->assertSame('2028-02-29 10:00:00', DB::table('tenant_subscriptions')->where('id', $c2->json('data.tenant_subscription_id'))->value('expires_at'));
    }

    public function test_wrong_merchant_amount_currency_or_module_grants_nothing(): void
    {
        $this->seedPlatformModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantWithOwner('mismatch-shop');
        $modulePlanId = $this->createModulePlan(['pos'], 15.00, 14);
        $entitlement = app(ModuleEntitlementService::class);

        Sanctum::actingAs($owner);

        // Module outside plan catalog is rejected
        $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'hrm',
        ])->assertStatus(422);

        $checkout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $ref = $checkout->json('data.payment.merchant_reference');

        // Wrong merchant_id
        $badMerchant = [
            'event_id' => 'evt_bad_merchant',
            'event_type' => 'payment.succeeded',
            'merchant_id' => 'WRONG_MERCHANT',
            'merchant_reference' => $ref,
            'status' => 'paid',
            'paid_amount' => '15.00',
            'paid_currency' => 'USD',
        ];
        $sig1 = 'sha256='.hash_hmac('sha256', (string) json_encode($badMerchant), $this->webhookSecret);
        $this->withHeaders(['X-Signature' => $sig1])->postJson("/api/v1/billing/webhooks/{$provider->uuid}", $badMerchant);

        // Wrong amount
        $this->sendSignedPaidWebhook($provider, $ref, 14.99, 'USD', 'evt_bad_amount');

        // Wrong currency
        $this->sendSignedPaidWebhook($provider, $ref, 15.00, 'KHR', 'evt_bad_currency');

        $this->assertFalse($entitlement->checkAccess('pos', $tenant->id, $owner)['allowed']);
    }

    public function test_reconciler_recheck_leaves_concurrently_renewed_subscription_active(): void
    {
        $this->seedPlatformModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantWithOwner('concurrent-shop');
        $modulePlanId = $this->createModulePlan(['pos'], 15.00, 14);
        $billing = app(PlatformSubscriptionPaymentService::class);

        Sanctum::actingAs($owner);
        Carbon::setTestNow(Carbon::parse('2026-02-01 09:00:00', 'UTC'));
        $c1 = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $subId = $c1->json('data.tenant_subscription_id');
        $this->sendSignedPaidWebhook($provider, $c1->json('data.payment.merchant_reference'), 15.00);

        // At exact grace deadline, simulate renewal arriving before suspension commits
        Carbon::setTestNow(Carbon::parse('2026-03-15 09:00:00', 'UTC'));
        $c2 = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $this->sendSignedPaidWebhook($provider, $c2->json('data.payment.merchant_reference'), 15.00);

        // Running reconciler immediately after must NOT suspend the renewed contract
        $result = $billing->reconcilePendingAndExpired(14);
        $this->assertSame(0, $result['suspended']);
        $this->assertSame('active', DB::table('tenant_subscriptions')->where('id', $subId)->value('status'));
    }

    public function test_existing_legacy_and_trial_customers_retain_intended_access(): void
    {
        $this->seedPlatformModules();
        [$trialTenant, $trialOwner] = $this->createTenantWithOwner('trial-shop', 'trial');
        DB::table('tenants')->where('id', $trialTenant->id)->update([
            'status' => 'trial',
            'trial_ends_at' => now()->addDays(7),
            'enabled_modules' => json_encode(['pos', 'crm']),
        ]);

        $entitlement = app(ModuleEntitlementService::class);
        $this->assertTrue($entitlement->checkAccess('pos', $trialTenant->id, $trialOwner)['allowed']);
        $this->assertTrue($entitlement->checkAccess('crm', $trialTenant->id, $trialOwner)['allowed']);
        $this->assertFalse($entitlement->checkAccess('hrm', $trialTenant->id, $trialOwner)['allowed']);
    }

    public function test_billing_subscription_endpoint_returns_module_access_matrix_for_module_and_family_plans(): void
    {
        $this->seedPlatformModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantWithOwner('matrix-shop');
        $modulePlanId = $this->createModulePlan(['pos', 'hrm', 'crm'], 19.00, 14);
        $familyPlanId = $this->createFamilyPlan(49.00, 14);

        Sanctum::actingAs($owner);
        Carbon::setTestNow(Carbon::parse('2026-03-01 09:00:00', 'UTC'));

        // 1. Purchase only POS -> POS is unlocked ('module'), HRM and CRM are locked, all covered_by_family = true
        $posCheckout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $this->sendSignedPaidWebhook($provider, $posCheckout->json('data.payment.merchant_reference'), 19.00);

        $subRes = $this->getJson('/api/v1/billing/subscription')->assertOk();
        $matrix = collect($subRes->json('data.module_access'))->keyBy('module_id');

        $this->assertTrue($matrix['pos']['unlocked']);
        $this->assertSame('module', $matrix['pos']['access_source']);
        $this->assertTrue($matrix['pos']['covered_by_family']);

        $this->assertFalse($matrix['hrm']['unlocked']);
        $this->assertSame('locked', $matrix['hrm']['access_source']);
        $this->assertTrue($matrix['hrm']['covered_by_family']);

        $this->assertFalse($matrix['crm']['unlocked']);
        $this->assertSame('locked', $matrix['crm']['access_source']);

        // 2. Purchase Family -> HRM and CRM unlock via 'family' while POS retains its own 'module' grant
        $familyCheckout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $familyPlanId,
            'provider_account_id' => $provider->id,
        ])->assertCreated();
        $this->sendSignedPaidWebhook($provider, $familyCheckout->json('data.payment.merchant_reference'), 49.00);

        $familyRes = $this->getJson('/api/v1/billing/subscription')->assertOk();
        $familyMatrix = collect($familyRes->json('data.module_access'))->keyBy('module_id');

        $this->assertTrue($familyMatrix['pos']['unlocked']);
        $this->assertTrue($familyMatrix['hrm']['unlocked']);
        $this->assertSame('family', $familyMatrix['hrm']['access_source']);
        $this->assertTrue($familyMatrix['crm']['unlocked']);
        $this->assertSame('family', $familyMatrix['crm']['access_source']);
    }

    public function test_bill_subscription_as_paid_module_stays_independent_from_pos_suspension_refund_and_scheduled_family_switch(): void
    {
        $this->seedPlatformModules();
        DB::table('platform_modules')->updateOrInsert(
            ['id' => 'bill-subscription'],
            [
                'name' => 'Bill-Subscription',
                'category' => 'Finance & Billing',
                'description' => 'Paid business module for recurring vendor expenses',
                'icon' => 'Zap',
                'href' => '/subscription',
                'is_core' => false,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantWithOwner('bill-and-pos');
        [$otherTenant, $otherOwner] = $this->createTenantWithOwner('other-shop');
        $modulePlanId = $this->createModulePlan(['bill-subscription', 'pos'], 19.00, 14);
        $familyPlanId = $this->createFamilyPlan(49.00, 14);
        $entitlement = app(ModuleEntitlementService::class);

        Sanctum::actingAs($owner);

        // 1. Buy Bill-Subscription on Feb 10 09:00 UTC -> expires March 10 09:00 UTC
        Carbon::setTestNow(Carbon::parse('2026-02-10 09:00:00', 'UTC'));
        $billCheckout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'bill-subscription',
        ])->assertCreated();
        $billSubId = $billCheckout->json('data.tenant_subscription_id');
        $this->sendSignedPaidWebhook($provider, $billCheckout->json('data.payment.merchant_reference'), 19.00);

        // 2. Buy POS on Feb 1 09:00 UTC -> expires March 1 09:00 UTC, grace ends March 15 09:00 UTC
        Carbon::setTestNow(Carbon::parse('2026-02-01 09:00:00', 'UTC'));
        $posCheckout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $posSubId = $posCheckout->json('data.tenant_subscription_id');
        $posRef = $posCheckout->json('data.payment.merchant_reference');
        $this->sendSignedPaidWebhook($provider, $posRef, 19.00);

        // Buying POS never cancelled or extended Bill-Subscription
        $this->assertSame('active', DB::table('tenant_subscriptions')->where('id', $billSubId)->value('status'));
        $this->assertSame('2026-03-10 09:00:00', DB::table('tenant_subscriptions')->where('id', $billSubId)->value('expires_at'));

        // Cross-tenant isolation: other tenant has neither module
        $this->assertFalse($entitlement->checkAccess('bill-subscription', $otherTenant->id, $otherOwner)['allowed']);
        $this->assertFalse($entitlement->checkAccess('pos', $otherTenant->id, $otherOwner)['allowed']);

        // 3. POS allowed at March 15 08:59:59 UTC, denied at March 15 09:00:00 UTC precisely
        Carbon::setTestNow(Carbon::parse('2026-03-15 08:59:59', 'UTC'));
        $this->assertTrue($entitlement->checkAccess('pos', $tenant->id, $owner)['allowed']);

        Carbon::setTestNow(Carbon::parse('2026-03-15 09:00:00', 'UTC'));
        $this->assertFalse($entitlement->checkAccess('pos', $tenant->id, $owner)['allowed']);

        // Bill-Subscription (grace until March 24) and platform billing routes remain accessible
        $this->assertTrue($entitlement->checkAccess('bill-subscription', $tenant->id, $owner)['allowed']);
        $this->getJson('/api/v1/billing/subscription')->assertOk();
        $this->getJson('/api/v1/billing/payments')->assertOk();

        // 4. Scheduled Family switch starts at latest paid-through date (renew Bill-Subscription first so paid-through is April 15)
        $billRenew = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $modulePlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'bill-subscription',
        ])->assertCreated();
        $this->sendSignedPaidWebhook($provider, $billRenew->json('data.payment.merchant_reference'), 19.00);

        $scheduledFamily = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $familyPlanId,
            'provider_account_id' => $provider->id,
            'schedule_after_existing' => true,
        ])->assertCreated();
        $scheduledFamilySubId = $scheduledFamily->json('data.tenant_subscription_id');
        $this->sendSignedPaidWebhook($provider, $scheduledFamily->json('data.payment.merchant_reference'), 49.00);

        $this->assertSame('2026-04-15 09:00:00', DB::table('tenant_subscriptions')->where('id', $scheduledFamilySubId)->value('starts_at'));
        $this->assertSame('2026-05-15 09:00:00', DB::table('tenant_subscriptions')->where('id', $scheduledFamilySubId)->value('expires_at'));

        // 5. Refund webhook on POS revokes only POS and never cancels Bill-Subscription
        $refundPayload = [
            'event_id' => 'evt_refund_pos_1',
            'event_type' => 'payment.refunded',
            'merchant_id' => $provider->merchant_id,
            'merchant_reference' => $posRef,
            'status' => 'refunded',
            'paid_amount' => '19.00',
            'paid_currency' => 'USD',
        ];
        $refundSig = 'sha256='.hash_hmac('sha256', (string) json_encode($refundPayload), $this->webhookSecret);
        $this->withHeaders(['X-Signature' => $refundSig])
            ->postJson("/api/v1/billing/webhooks/{$provider->uuid}", $refundPayload)
            ->assertOk();

        $this->assertSame('cancelled', DB::table('tenant_subscriptions')->where('id', $posSubId)->value('status'));
        $this->assertSame('active', DB::table('tenant_subscriptions')->where('id', $billSubId)->value('status'));
        $this->assertTrue($entitlement->checkAccess('bill-subscription', $tenant->id, $owner)['allowed']);
    }

    public function test_family_tier_upgrade_and_monthly_to_annual_module_renewal_update_plan_quotas_and_cycle(): void
    {
        $this->seedPlatformModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantWithOwner('upgrade-tier-shop');
        DB::table('tenants')->where('id', $tenant->id)->update([
            'max_outlets' => 1,
            'max_registers' => 2,
            'max_users' => 5,
        ]);

        $starterFamilyId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Starter Family',
            'slug' => 'family_starter_test',
            'price' => 19.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'plan_type' => 'family',
            'grace_period_days' => 14,
            'max_outlets' => 1,
            'max_registers' => 2,
            'max_users' => 5,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $businessFamilyId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Business Family',
            'slug' => 'family_business_test',
            'price' => 39.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'plan_type' => 'family',
            'grace_period_days' => 14,
            'max_outlets' => 3,
            'max_registers' => 6,
            'max_users' => 20,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($owner);
        Carbon::setTestNow(Carbon::parse('2026-03-01 09:00:00', 'UTC'));

        // 1. Buy Starter Family -> expires April 1
        $c1 = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $starterFamilyId,
            'provider_account_id' => $provider->id,
        ])->assertCreated();
        $starterSubId = $c1->json('data.tenant_subscription_id');
        $this->sendSignedPaidWebhook($provider, $c1->json('data.payment.merchant_reference'), 19.00);

        // 2. Immediate upgrade to Business Family -> prorated credit ($39 - $19 = $20), supersedes Starter, grants 1 month (April 1), upgrades quotas
        $c2 = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $businessFamilyId,
            'provider_account_id' => $provider->id,
        ])->assertCreated();
        $businessSubId = $c2->json('data.tenant_subscription_id');
        $this->assertNotSame($starterSubId, $businessSubId);
        $this->assertEquals(20.00, (float) $c2->json('data.payment.expected_amount'));
        $this->sendSignedPaidWebhook($provider, $c2->json('data.payment.merchant_reference'), 20.00);

        $this->assertSame('cancelled', DB::table('tenant_subscriptions')->where('id', $starterSubId)->value('status'));
        $this->assertSame('active', DB::table('tenant_subscriptions')->where('id', $businessSubId)->value('status'));
        $this->assertSame($businessFamilyId, (int) DB::table('tenant_subscriptions')->where('id', $businessSubId)->value('plan_id'));
        $this->assertSame('2026-04-01 09:00:00', DB::table('tenant_subscriptions')->where('id', $businessSubId)->value('expires_at'));
        $this->assertSame(3, (int) $tenant->fresh()->max_outlets);
        $this->assertSame(20, (int) $tenant->fresh()->max_users);

        // 3. Monthly -> Annual cycle switch on individual module extends by 1 full year
        [$modTenant, $modOwner] = $this->createTenantWithOwner('annual-switch-shop');
        $posPlanId = $this->createModulePlan(['pos'], 5.00, 14);
        Sanctum::actingAs($modOwner);

        $m1 = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $posPlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
            'billing_cycle' => 'monthly',
        ])->assertCreated();
        $this->sendSignedPaidWebhook($provider, $m1->json('data.payment.merchant_reference'), 5.00);

        $m2 = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $posPlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
            'billing_cycle' => 'annual',
        ])->assertCreated();
        $annualSubId = $m2->json('data.tenant_subscription_id');
        $this->sendSignedPaidWebhook($provider, $m2->json('data.payment.merchant_reference'), 50.00);

        $this->assertSame('annual', DB::table('tenant_subscriptions')->where('id', $annualSubId)->value('billing_cycle'));
        $this->assertSame('2027-04-01 09:00:00', DB::table('tenant_subscriptions')->where('id', $annualSubId)->value('expires_at'));
    }

    public function test_plan_type_query_filter_and_tenant_module_activation_payment_enforcement(): void
    {
        $this->seedPlatformModules();
        DB::table('platform_modules')->updateOrInsert(
            ['id' => 'bill-subscription'],
            [
                'name' => 'Bill-Subscription',
                'category' => 'Finance & Billing',
                'description' => 'Paid business module',
                'icon' => 'Zap',
                'href' => '/subscription',
                'is_core' => false,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
        DB::table('platform_modules')->updateOrInsert(
            ['id' => 'pos-management'],
            [
                'name' => 'POS Management',
                'category' => 'Operations',
                'description' => 'POS',
                'icon' => 'pos',
                'href' => '/pos',
                'is_core' => false,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantWithOwner('unpaid-gate-shop');
        $billPlanId = $this->createModulePlan(['bill-subscription'], 3.00, 14);
        $familyPlanId = $this->createFamilyPlan(19.00, 14);

        Sanctum::actingAs($owner);
        Carbon::setTestNow(Carbon::parse('2026-03-01 09:00:00', 'UTC'));

        // 1. Plan listing filter: ?plan_type=family vs ?plan_type=module
        $familyOnly = $this->getJson('/api/v1/tenants/subscription-plans?plan_type=family')->assertOk();
        $this->assertCount(1, $familyOnly->json('data'));
        $this->assertSame('family', $familyOnly->json('data.0.plan_type'));

        $moduleOnly = $this->getJson('/api/v1/tenants/subscription-plans?plan_type=module')->assertOk();
        $this->assertCount(1, $moduleOnly->json('data'));
        $this->assertSame('module', $moduleOnly->json('data.0.plan_type'));

        // 2. Never paid -> PUT /tenants/modules returns 403 PAYMENT_REQUIRED
        $this->putJson('/api/v1/tenants/modules', ['modules' => ['bill-subscription']])
            ->assertStatus(403)
            ->assertJson([
                'success' => false,
                'code' => 'PAYMENT_REQUIRED',
                'module' => 'bill-subscription',
            ]);

        // 3. Pending checkout (not yet paid) -> still 403 PAYMENT_REQUIRED
        $checkout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $billPlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'bill-subscription',
        ])->assertCreated();

        $this->putJson('/api/v1/tenants/modules', ['modules' => ['bill-subscription']])
            ->assertStatus(403)
            ->assertJsonPath('code', 'PAYMENT_REQUIRED');

        // 4. Paid Bill-Subscription -> Bill-Subscription allowed, POS returns 403 MODULE_NOT_SUBSCRIBED
        $this->sendSignedPaidWebhook($provider, $checkout->json('data.payment.merchant_reference'), 3.00);
        $this->putJson('/api/v1/tenants/modules', ['modules' => ['bill-subscription']])->assertOk();
        $this->putJson('/api/v1/tenants/modules', ['modules' => ['bill-subscription', 'pos-management']])
            ->assertStatus(403)
            ->assertJson([
                'success' => false,
                'code' => 'MODULE_NOT_SUBSCRIBED',
                'module' => 'pos-management',
            ]);

        // 5. After 14-day grace deadline expires -> 403 SUBSCRIPTION_EXPIRED
        Carbon::setTestNow(Carbon::parse('2026-04-15 09:00:00', 'UTC'));
        $this->putJson('/api/v1/tenants/modules', ['modules' => ['bill-subscription']])
            ->assertStatus(403)
            ->assertJson([
                'success' => false,
                'code' => 'SUBSCRIPTION_EXPIRED',
                'module' => 'bill-subscription',
            ]);

        // 6. Paid Family Plan -> both Bill-Subscription and POS Management allowed
        $familyCheckout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $familyPlanId,
            'provider_account_id' => $provider->id,
        ])->assertCreated();
        $this->sendSignedPaidWebhook($provider, $familyCheckout->json('data.payment.merchant_reference'), 19.00);

        $this->putJson('/api/v1/tenants/modules', ['modules' => ['bill-subscription', 'pos-management']])->assertOk();
    }

    public function test_direct_payment_verification_blocks_unverified_paid_contracts_and_preserves_access_during_pending_renewal(): void
    {
        $this->seedPlatformModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantWithOwner('direct-pay-verify');
        $posPlanId = $this->createModulePlan(['pos'], 5.00, 14);
        $entitlement = app(ModuleEntitlementService::class);

        Sanctum::actingAs($owner);
        Carbon::setTestNow(Carbon::parse('2026-03-01 09:00:00', 'UTC'));

        // 1. Tampered/unpaid active subscription row with agreed_price > 0 and no verified payment grants nothing
        $unpaidSubId = DB::table('tenant_subscriptions')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'plan_id' => $posPlanId,
            'plan_name' => 'module_pos',
            'plan_type' => 'module',
            'status' => 'active',
            'agreed_price' => 5.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'grace_period_ends_at' => now()->addMonth()->addDays(14),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subscription_entitlements')->insert([
            'tenant_subscription_id' => $unpaidSubId,
            'module_id' => 'pos',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse($entitlement->checkAccess('pos', $tenant->id, $owner)['allowed']);

        // 2. Properly paid subscription grants access, and a subsequent pending renewal preserves that access
        [$paidTenant, $paidOwner] = $this->createTenantWithOwner('pending-renewal-keep');
        Sanctum::actingAs($paidOwner);

        $c1 = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $posPlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $this->sendSignedPaidWebhook($provider, $c1->json('data.payment.merchant_reference'), 5.00);
        $this->assertTrue($entitlement->checkAccess('pos', $paidTenant->id, $paidOwner)['allowed']);

        // Initiate a pending renewal (not paid yet) -> previously paid access MUST remain enabled
        $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $posPlanId,
            'provider_account_id' => $provider->id,
            'module_id' => 'pos',
        ])->assertCreated();
        $entitlement->invalidateTenantCache($paidTenant->id);
        $this->assertTrue($entitlement->checkAccess('pos', $paidTenant->id, $paidOwner)['allowed']);
    }
}

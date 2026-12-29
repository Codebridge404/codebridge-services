<?php

namespace Tests\Feature\Billing;

use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Organization\Tenant;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use App\Services\ModuleEntitlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BillingSummaryAndRenewalApiTest extends TestCase
{
    use RefreshDatabase;

    private string $webhookSecret = 'summary_renewal_secret_2026';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedPaidModules(): void
    {
        $now = now();
        foreach ([
            ['id' => 'pos-management', 'name' => 'POS Management', 'category' => 'Core Commerce', 'description' => 'POS', 'icon' => 'pos', 'href' => '/pos', 'is_core' => false, 'is_active' => true],
            ['id' => 'inventory-suite', 'name' => 'Inventory', 'category' => 'Supply Chain', 'description' => 'Inv', 'icon' => 'inv', 'href' => '/inventory', 'is_core' => false, 'is_active' => true],
            ['id' => 'bill-subscription', 'name' => 'Bill-Subscription', 'category' => 'Finance', 'description' => 'Bill', 'icon' => 'bill', 'href' => '/subscription', 'is_core' => false, 'is_active' => true],
        ] as $mod) {
            DB::table('platform_modules')->updateOrInsert(
                ['id' => $mod['id']],
                array_merge($mod, ['created_at' => $now, 'updated_at' => $now])
            );
        }
    }

    private function createProvider(): PaymentProviderAccount
    {
        return PaymentProviderAccount::create([
            'name' => 'Sandbox KHQR',
            'provider' => 'bakong_khqr',
            'merchant_id' => 'MERCHANT_API_TEST',
            'environment' => 'sandbox',
            'api_base_url' => 'https://bakong.test',
            'api_key_encrypted' => Crypt::encryptString($this->webhookSecret),
            'is_active' => true,
        ]);
    }

    private function createTenantAndAdmin(string $slug, string $tier = 'business_runner'): array
    {
        $tenant = Tenant::create([
            'name' => 'Org '.strtoupper($slug),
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
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$tenant, $owner];
    }

    public function test_super_admin_subscription_plans_summary_counts_monthly_and_annual_subscribers_by_plan_id(): void
    {
        $this->seedPaidModules();

        $familyPlanId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'slug' => 'family_business',
            'name' => 'Business Family',
            'plan_type' => 'family',
            'grace_period_days' => 14,
            'price' => 39.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'max_outlets' => 3,
            'max_registers' => 6,
            'max_users' => 20,
            'features_json' => json_encode([
                'tier_code' => 'business',
                'price_annual' => 390.00,
                'modules_included' => ['All Business Modules'],
            ]),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [$tenantMonthly] = $this->createTenantAndAdmin('monthly-shop');
        [$tenantAnnual] = $this->createTenantAndAdmin('annual-shop');

        DB::table('tenant_subscriptions')->insert([
            [
                'tenant_id' => $tenantMonthly->id,
                'plan_id' => $familyPlanId,
                'plan_name' => 'family_business',
                'plan_type' => 'family',
                'billing_cycle' => 'monthly',
                'price' => 39.00,
                'currency' => 'USD',
                'status' => 'active',
                'starts_at' => now(),
                'expires_at' => now()->addMonth(),
                'grace_period_ends_at' => now()->addMonth()->addDays(14),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $tenantAnnual->id,
                'plan_id' => $familyPlanId,
                'plan_name' => 'family_business',
                'plan_type' => 'family',
                'billing_cycle' => 'annual',
                'price' => 390.00,
                'currency' => 'USD',
                'status' => 'active',
                'starts_at' => now(),
                'expires_at' => now()->addYear(),
                'grace_period_ends_at' => now()->addYear()->addDays(14),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);
        Sanctum::actingAs($superAdmin);

        $response = $this->getJson('/api/v1/super-admin/subscription-plans');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('summary.total_subscribers', 2)
            ->assertJsonPath('summary.estimated_mrr', 71.5)
            ->assertJsonPath('summary.estimated_arr', 858);

        $businessPlan = collect($response->json('data'))->firstWhere('slug', 'family_business');
        $this->assertNotNull($businessPlan);
        $this->assertSame(2, $businessPlan['activeTenantsCount']);
    }

    public function test_billing_subscription_api_reflects_active_grace_expired_and_renewed_module_access(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 10:00:00', 'UTC'));
        $this->seedPaidModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantAndAdmin('renew-shop');

        $familyPlanId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'slug' => 'family_starter',
            'name' => 'Starter Family',
            'plan_type' => 'family',
            'grace_period_days' => 14,
            'price' => 19.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'max_outlets' => 1,
            'max_registers' => 2,
            'max_users' => 5,
            'features_json' => json_encode(['tier_code' => 'starter', 'price_annual' => 190.00]),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(PlatformSubscriptionPaymentService::class);
        $entitlements = app(ModuleEntitlementService::class);

        $sendSignedPaidWebhook = function (string $merchantRef, float $amount) use ($provider): void {
            $payload = [
                'event_id' => 'evt_'.Str::random(12),
                'event_type' => 'payment.succeeded',
                'merchant_id' => $provider->merchant_id,
                'merchant_reference' => $merchantRef,
                'tran_id' => 'TXN_'.Str::random(10),
                'status' => 'paid',
                'paid_amount' => number_format($amount, 2, '.', ''),
                'paid_currency' => 'USD',
            ];
            $raw = (string) json_encode($payload);
            $sig = 'sha256='.hash_hmac('sha256', $raw, $this->webhookSecret);

            $this->withHeaders(['X-Signature' => $sig])
                ->postJson("/api/v1/billing/webhooks/{$provider->uuid}", $payload)
                ->assertOk();
        };

        Sanctum::actingAs($owner);

        // 1. Checkout & verify payment via real API endpoints -> all paid modules unlocked
        $checkoutRes = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $familyPlanId,
            'billing_cycle' => 'monthly',
            'provider_account_id' => $provider->id,
        ])->assertCreated();

        $merchantRef1 = (string) $checkoutRes->json('data.payment.merchant_reference');
        $sendSignedPaidWebhook($merchantRef1, 19.00);

        $activeRes = $this->getJson('/api/v1/billing/subscription');
        $activeRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.usage.staff_used', 1);

        $activeMatrix = collect($activeRes->json('data.module_access'))->keyBy('module_id');
        $this->assertTrue($activeMatrix['pos-management']['unlocked']);
        $this->assertTrue($activeMatrix['bill-subscription']['unlocked']);

        // 2. Past expiry, inside 14-day grace -> still unlocked (past_due after reconcile)
        Carbon::setTestNow(Carbon::parse('2027-02-05 10:00:00', 'UTC'));
        $service->reconcilePendingAndExpired();
        $entitlements->invalidateTenantCache($tenant->id);

        $graceRes = $this->getJson('/api/v1/billing/subscription');
        $graceRes->assertOk();
        $graceMatrix = collect($graceRes->json('data.module_access'))->keyBy('module_id');
        $this->assertTrue($graceMatrix['pos-management']['unlocked']);
        $this->assertSame('past_due', $graceMatrix['pos-management']['status']);

        // 3. Past 14-day grace cutoff -> all paid modules locked & suspended
        Carbon::setTestNow(Carbon::parse('2027-02-12 10:00:00', 'UTC'));
        $service->reconcilePendingAndExpired();
        $entitlements->invalidateTenantCache($tenant->id);

        $expiredRes = $this->getJson('/api/v1/billing/subscription');
        $expiredRes->assertOk();
        $expiredMatrix = collect($expiredRes->json('data.module_access'))->keyBy('module_id');
        $this->assertFalse($expiredMatrix['pos-management']['unlocked']);
        $this->assertFalse($expiredMatrix['inventory-suite']['unlocked']);
        $this->assertFalse($expiredMatrix['bill-subscription']['unlocked']);
        $this->assertSame('locked', $expiredMatrix['pos-management']['status']);

        // 4. Pay again (annual renewal) -> all paid modules immediately unlocked
        $renewRes = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $familyPlanId,
            'billing_cycle' => 'annual',
            'provider_account_id' => $provider->id,
        ])->assertCreated();

        $merchantRef2 = (string) $renewRes->json('data.payment.merchant_reference');
        $sendSignedPaidWebhook($merchantRef2, 190.00);

        $renewedRes = $this->getJson('/api/v1/billing/subscription');
        $renewedRes->assertOk();
        $renewedMatrix = collect($renewedRes->json('data.module_access'))->keyBy('module_id');
        $this->assertTrue($renewedMatrix['pos-management']['unlocked']);
        $this->assertTrue($renewedMatrix['inventory-suite']['unlocked']);
        $this->assertTrue($renewedMatrix['bill-subscription']['unlocked']);
        $this->assertSame('active', $renewedMatrix['pos-management']['status']);
    }

    public function test_renewal_blocks_duplicate_pending_payments_and_pending_upgrade_does_not_inflate_usage_and_cashier_can_read_entitlements(): void
    {
        $this->seedPaidModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantAndAdmin('review-shop');
        $tenant->update(['max_users' => 25, 'max_outlets' => 2, 'max_registers' => 4]);

        $posPlanId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'slug' => 'module_pos_management',
            'name' => 'POS Management',
            'plan_type' => 'module',
            'grace_period_days' => 14,
            'price' => 5.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'max_outlets' => 1,
            'max_registers' => 2,
            'max_users' => 10,
            'features_json' => json_encode(['tier_code' => 'pos', 'price_annual' => 50.00, 'module_keys' => ['pos-management']]),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subscription_plan_modules')->insert(['plan_id' => $posPlanId, 'module_id' => 'pos-management']);

        $enterpriseFamilyId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'slug' => 'family_enterprise',
            'name' => 'Enterprise Family',
            'plan_type' => 'family',
            'grace_period_days' => 14,
            'price' => 199.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'max_outlets' => 50,
            'max_registers' => 100,
            'max_users' => 175,
            'features_json' => json_encode(['tier_code' => 'enterprise', 'price_annual' => 1990.00]),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($owner);

        // Purchase POS and settle payment
        $first = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $posPlanId,
            'billing_cycle' => 'monthly',
            'provider_account_id' => $provider->id,
            'module_id' => 'pos-management',
        ])->assertCreated();

        $payload = [
            'event_id' => 'evt_pos_paid_1',
            'event_type' => 'payment.succeeded',
            'merchant_id' => $provider->merchant_id,
            'merchant_reference' => (string) $first->json('data.payment.merchant_reference'),
            'tran_id' => 'TXN_POS_001',
            'status' => 'paid',
            'paid_amount' => '5.00',
            'paid_currency' => 'USD',
        ];
        $sig = 'sha256='.hash_hmac('sha256', (string) json_encode($payload), $this->webhookSecret);
        $this->withHeaders(['X-Signature' => $sig])
            ->postJson("/api/v1/billing/webhooks/{$provider->uuid}", $payload)
            ->assertOk();

        // Finding #2: First renewal succeeds (201), second identical renewal is rejected (422)
        $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $posPlanId,
            'billing_cycle' => 'monthly',
            'provider_account_id' => $provider->id,
            'module_id' => 'pos-management',
        ])->assertCreated();

        $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $posPlanId,
            'billing_cycle' => 'monthly',
            'provider_account_id' => $provider->id,
            'module_id' => 'pos-management',
        ])->assertUnprocessable();

        // Finding #8: Pending Family upgrade (175 staff) must NOT inflate usage.max_staff (stays 25)
        $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $enterpriseFamilyId,
            'billing_cycle' => 'monthly',
            'provider_account_id' => $provider->id,
            'schedule_after_existing' => true,
        ])->assertCreated();

        $subSummary = $this->getJson('/api/v1/billing/subscription')->assertOk();
        $subSummary->assertJsonPath('data.usage.max_staff', 25)
            ->assertJsonPath('data.pending_limits.max_staff', 175);

        // Finding #3: Cashier can read /billing/entitlements (no payments) while /billing/subscription stays 403
        $cashier = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'cashier',
            'is_active' => true,
        ]);
        Sanctum::actingAs($cashier);

        $this->getJson('/api/v1/billing/subscription')->assertForbidden();
        $entRes = $this->getJson('/api/v1/billing/entitlements')->assertOk();
        $this->assertArrayNotHasKey('payments', $entRes->json('data'));
        $entMatrix = collect($entRes->json('data.module_access'))->keyBy('module_id');
        $this->assertTrue($entMatrix['pos-management']['unlocked']);

        // Finding #3 (POS PIN quick-switch session): pos:access scoped token can read /billing/entitlements (200)
        // while /billing/subscription remains 403
        Sanctum::actingAs($cashier, ['pos:access']);
        $this->getJson('/api/v1/billing/subscription')->assertForbidden();
        $posPinEnt = $this->getJson('/api/v1/billing/entitlements')->assertOk();
        $this->assertArrayNotHasKey('payments', $posPinEnt->json('data'));
        $posPinMatrix = collect($posPinEnt->json('data.module_access'))->keyBy('module_id');
        $this->assertTrue($posPinMatrix['pos-management']['unlocked']);

        // Finding #7 (empty active module plan rejected on create and update)
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        Sanctum::actingAs($superAdmin);

        $this->postJson('/api/v1/super-admin/subscription-plans', [
            'name' => 'Empty Module Plan',
            'tier_code' => 'pos',
            'plan_type' => 'module',
            'priceMonthly' => 5,
            'maxOutlets' => 1,
            'maxRegisters' => 1,
            'maxStaff' => 5,
            'module_keys' => [],
            'is_active' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors(['module_keys']);

        $this->patchJson("/api/v1/super-admin/subscription-plans/{$posPlanId}", [
            'module_keys' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors(['module_keys']);
    }
}

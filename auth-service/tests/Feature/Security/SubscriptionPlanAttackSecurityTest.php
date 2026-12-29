<?php

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Organization\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionPlanAttackSecurityTest extends TestCase
{
    use RefreshDatabase;

    private string $webhookSecret = 'attack_test_webhook_secret_2026';

    private function seedPaidModules(): void
    {
        $now = now();
        foreach ([
            ['id' => 'pos-management', 'name' => 'POS Management', 'category' => 'Core Commerce', 'description' => 'POS', 'icon' => 'pos', 'href' => '/pos', 'is_core' => false, 'is_active' => true],
            ['id' => 'meeting-management', 'name' => 'Meeting Management (MMS)', 'category' => 'Facilities', 'description' => 'MMS', 'icon' => 'mms', 'href' => '/meetings', 'is_core' => false, 'is_active' => true],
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
            'name' => 'Bakong Attack Test',
            'provider' => 'bakong_khqr',
            'merchant_id' => 'MERCHANT_SEC_01',
            'environment' => 'sandbox',
            'api_base_url' => 'https://bakong.test',
            'api_key_encrypted' => Crypt::encryptString($this->webhookSecret),
            'is_active' => true,
        ]);
    }

    private function createTenantAdmin(string $slug): array
    {
        $tenant = Tenant::create([
            'name' => 'Tenant '.strtoupper($slug),
            'slug' => $slug.'-'.Str::lower(Str::random(4)),
            'status' => 'active',
            'client_tier' => 'free_personal',
        ]);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'organization',
            'is_active' => true,
        ]);

        DB::table('tenant_users')->insertOrIgnore([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$tenant, $user];
    }

    public function test_checkout_ignores_client_tampered_price_total_status_expiry_and_tenant_id(): void
    {
        $this->seedPaidModules();
        $provider = $this->createProvider();
        [$attackerTenant, $attacker] = $this->createTenantAdmin('attacker');
        [$victimTenant] = $this->createTenantAdmin('victim');

        $planId = DB::table('subscription_plans')->insertGetId([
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
            'features_json' => json_encode(['tier_code' => 'business', 'price_annual' => 390.00]),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($attacker);

        // Attacker tries to inject price=0.01, total=0, status=active, expires_at=2099, and victim tenant_id
        $response = $this->withHeaders(['X-Tenant-ID' => (string) $victimTenant->id])
            ->postJson('/api/v1/billing/checkout', [
                'plan_id' => $planId,
                'provider_account_id' => $provider->id,
                'billing_cycle' => 'monthly',
                'price' => 0.01,
                'total' => 0,
                'amount' => 0.01,
                'expected_amount' => 0.01,
                'currency' => 'KHR',
                'status' => 'active',
                'expires_at' => '2099-12-31 00:00:00',
                'tenant_id' => $victimTenant->id,
            ]);

        $response->assertCreated();
        $payment = $response->json('data.payment');
        $subId = (int) $response->json('data.tenant_subscription_id');

        // Server MUST use plan_id's authoritative price ($39.00 USD) and status=pending
        $this->assertEquals(39.00, (float) $payment['expected_amount']);
        $this->assertSame('USD', $payment['expected_currency']);
        $this->assertSame('pending', $payment['status']);

        $subRow = DB::table('tenant_subscriptions')->where('id', $subId)->first();
        $this->assertNotNull($subRow);
        $this->assertSame((int) $attackerTenant->id, (int) $subRow->tenant_id);
        $this->assertSame('pending', $subRow->status);
        $this->assertEquals(39.00, (float) $subRow->price);
        $this->assertNull($subRow->expires_at);

        // Victim tenant must remain completely untouched
        $this->assertSame(0, DB::table('tenant_subscriptions')->where('tenant_id', $victimTenant->id)->count());
    }

    public function test_non_super_admin_cannot_patch_put_post_or_delete_subscription_plan_prices(): void
    {
        [, $attacker] = $this->createTenantAdmin('plan-hacker');

        $planId = DB::table('subscription_plans')->insertGetId([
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
            'features_json' => json_encode(['tier_code' => 'business', 'price_annual' => 390.00]),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($attacker);

        // Attempt to edit price to $0.01 via PUT
        $this->putJson("/api/v1/super-admin/subscription-plans/{$planId}", [
            'priceMonthly' => 0.01,
            'priceAnnual' => 0.10,
        ])->assertForbidden();

        // Attempt to create a $0 Family plan via POST
        $this->postJson('/api/v1/super-admin/subscription-plans', [
            'name' => 'Free Hacker Family',
            'plan_type' => 'family',
            'priceMonthly' => 0,
            'priceAnnual' => 0,
        ])->assertForbidden();

        // Attempt to delete the plan
        $this->deleteJson("/api/v1/super-admin/subscription-plans/{$planId}")
            ->assertForbidden();

        // Attempt to self-assign a $0 subscription via Super Admin endpoint (PUT)
        $this->putJson("/api/v1/super-admin/tenants/{$attacker->tenant_id}/subscription", [
            'plan_name' => 'family_business',
            'billing_cycle' => 'annual',
            'price' => 0,
            'client_tier' => 'business_runner',
            'max_outlets' => 99,
            'max_registers' => 99,
            'max_users' => 99,
        ])->assertForbidden();

        // DB plan price MUST remain $39.00
        $this->assertEquals(39.00, (float) DB::table('subscription_plans')->where('id', $planId)->value('price'));
    }

    public function test_attacker_cannot_buy_cheap_module_plan_and_spoof_expensive_module_id(): void
    {
        $this->seedPaidModules();
        $provider = $this->createProvider();
        [, $attacker] = $this->createTenantAdmin('module-spoofer');

        $cheapMmsPlanId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'slug' => 'module_meeting_management',
            'name' => 'Meeting Management (MMS)',
            'plan_type' => 'module',
            'grace_period_days' => 14,
            'price' => 2.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'max_outlets' => 1,
            'max_registers' => 2,
            'max_users' => 10,
            'features_json' => json_encode([
                'tier_code' => 'meeting-management',
                'price_annual' => 20.00,
                'module_keys' => ['meeting-management'],
            ]),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('subscription_plan_modules')->insert([
            'plan_id' => $cheapMmsPlanId,
            'module_id' => 'meeting-management',
        ]);

        Sanctum::actingAs($attacker);

        // Attacker tries to checkout $2 MMS plan while requesting $5 POS module_id
        $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $cheapMmsPlanId,
            'provider_account_id' => $provider->id,
            'billing_cycle' => 'monthly',
            'module_id' => 'pos-management',
        ])->assertUnprocessable();
    }

    public function test_webhook_with_underpaid_amount_is_rejected_and_grants_zero_access(): void
    {
        $this->seedPaidModules();
        $provider = $this->createProvider();
        [$tenant, $owner] = $this->createTenantAdmin('underpay-attacker');

        $planId = DB::table('subscription_plans')->insertGetId([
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
            'features_json' => json_encode(['tier_code' => 'business', 'price_annual' => 390.00]),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($owner);
        $checkoutRes = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $planId,
            'provider_account_id' => $provider->id,
            'billing_cycle' => 'monthly',
        ])->assertCreated();

        $merchantRef = (string) $checkoutRes->json('data.payment.merchant_reference');
        $subId = (int) $checkoutRes->json('data.tenant_subscription_id');

        // Send a signed webhook with $0.01 instead of $39.00
        $payload = [
            'event_id' => 'evt_underpay_'.Str::random(8),
            'event_type' => 'payment.succeeded',
            'merchant_id' => $provider->merchant_id,
            'merchant_reference' => $merchantRef,
            'tran_id' => 'TXN_UNDERPAY_01',
            'status' => 'paid',
            'paid_amount' => '0.01',
            'paid_currency' => 'USD',
        ];
        $sig = 'sha256='.hash_hmac('sha256', (string) json_encode($payload), $this->webhookSecret);

        $webhookRes = $this->withHeaders(['X-Signature' => $sig])
            ->postJson("/api/v1/billing/webhooks/{$provider->uuid}", $payload);

        $this->assertContains($webhookRes->status(), [200, 422]);

        // Payment must NOT be marked paid, subscription must remain pending, and modules must remain locked
        $this->assertNotSame(
            'paid',
            DB::table('subscription_payments')->where('merchant_reference', $merchantRef)->value('status')
        );
        $this->assertSame('pending', DB::table('tenant_subscriptions')->where('id', $subId)->value('status'));
        $subRes = $this->getJson('/api/v1/billing/subscription')->assertOk();
        $matrix = collect($subRes->json('data.module_access'))->keyBy('module_id');
        $this->assertFalse($matrix['pos-management']['unlocked']);
    }
}

<?php

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Billing\SubscriptionBillingEvent;
use App\Models\Billing\SubscriptionPayment;
use App\Models\Organization\Outlet;
use App\Models\Organization\Tenant;
use App\Models\Subscription\SaasSubscription;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use App\Services\PasskeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionAndBillingSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createTenant(string $slug, string $tier = 'business_runner'): Tenant
    {
        return Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => ucfirst($slug),
            'slug' => $slug.'-'.Str::random(5),
            'status' => 'active',
            'client_tier' => $tier,
        ]);
    }

    private function createUser(Tenant $tenant, string $role): User
    {
        return User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => ucfirst($role).' User',
            'email' => $role.'-'.Str::random(6).'@example.com',
            'password' => bcrypt('Password123!'),
            'role' => $role,
            'is_active' => true,
        ]);
    }

    public function test_role_authorization_blocks_cashier_and_restricts_admin_only_actions(): void
    {
        $tenant = $this->createTenant('rbac-sub');
        $cashier = $this->createUser($tenant, 'cashier');
        $accountant = $this->createUser($tenant, 'accountant');
        $owner = $this->createUser($tenant, 'organization');

        Sanctum::actingAs($cashier);
        $this->getJson('/api/v1/subscriptions')->assertStatus(403);
        $this->postJson('/api/v1/subscriptions', [
            'name' => 'Figma',
            'amount' => 15,
            'billing_interval' => 'monthly',
            'start_date' => now()->toDateString(),
        ])->assertStatus(403);

        // Accountant can view & create subscriptions, but cannot create virtual cards or webhooks
        Sanctum::actingAs($accountant);
        $this->getJson('/api/v1/subscriptions')->assertOk();
        $this->postJson('/api/v1/subscriptions/webhooks', [
            'name' => 'Unauthorized Hook',
            'channel' => 'custom',
            'endpoint_url' => 'https://example.com/hook',
        ])->assertStatus(403);
        $this->postJson('/api/v1/subscriptions/payments/virtual-card', [
            'vendor_name' => 'Figma',
            'monthly_cap' => 50,
        ])->assertStatus(403);

        // Organization owner can register a valid HTTPS webhook
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/subscriptions/webhooks', [
            'name' => 'Owner Hook',
            'channel' => 'custom',
            'endpoint_url' => 'https://example.com/hook',
        ])->assertCreated();
    }

    public function test_forged_tenant_header_cannot_bypass_free_forever_quota(): void
    {
        $freeTenant = $this->createTenant('free-org', 'free_personal');
        $proTenant = $this->createTenant('pro-org', 'business_runner');
        $freeOwner = $this->createUser($freeTenant, 'organization');

        for ($i = 1; $i <= 5; $i++) {
            SaasSubscription::create([
                'tenant_id' => $freeTenant->id,
                'name' => "Tool {$i}",
                'category' => 'Productivity',
                'amount' => 10,
                'currency' => 'USD',
                'billing_interval' => 'monthly',
                'start_date' => now()->toDateString(),
                'next_renewal_date' => now()->addMonth()->toDateString(),
                'status' => 'active',
            ]);
        }

        Sanctum::actingAs($freeOwner);

        // Forging X-Tenant-Id of a Pro tenant must NOT bypass free_personal 5-item quota
        $this->withHeader('X-Tenant-Id', (string) $proTenant->id)
            ->postJson('/api/v1/subscriptions', [
                'name' => 'Tool 6',
                'amount' => 10,
                'billing_interval' => 'monthly',
                'start_date' => now()->toDateString(),
            ])
            ->assertStatus(402)
            ->assertJsonPath('code', 'SUBSCRIPTION_QUOTA_REACHED');
    }

    public function test_cost_splits_enforce_tenant_outlet_ownership_and_exact_minor_unit_rounding(): void
    {
        $tenantA = $this->createTenant('splits-a');
        $tenantB = $this->createTenant('splits-b');
        $ownerA = $this->createUser($tenantA, 'organization');
        $foreignOutlet = Outlet::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantB->id,
            'name' => 'Foreign Outlet',
            'code' => 'FOR-01',
            'is_active' => true,
        ]);

        $sub = SaasSubscription::create([
            'tenant_id' => $tenantA->id,
            'name' => 'Notion',
            'category' => 'Productivity',
            'amount' => 100.00,
            'currency' => 'USD',
            'billing_interval' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_renewal_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        Sanctum::actingAs($ownerA);

        // Foreign outlet rejected
        $this->postJson("/api/v1/subscriptions/{$sub->uuid}/splits", [
            'splits' => [
                ['target_type' => 'outlet', 'target_id' => $foreignOutlet->id, 'target_name' => 'Foreign', 'split_percentage' => 100],
            ],
        ])->assertStatus(422);

        // Exact minor-unit rounding
        $res = $this->postJson("/api/v1/subscriptions/{$sub->uuid}/splits", [
            'splits' => [
                ['target_type' => 'department', 'target_name' => 'Sales', 'split_percentage' => 33.33],
                ['target_type' => 'department', 'target_name' => 'Ops', 'split_percentage' => 33.33],
                ['target_type' => 'department', 'target_name' => 'Tech', 'split_percentage' => 33.34],
            ],
        ])->assertOk();

        $splits = collect($res->json('data'));
        $sum = $splits->sum(fn ($s) => (float) $s['allocated_amount']);
        $this->assertEqualsWithDelta(100.00, $sum, 0.0001);
    }

    public function test_outbound_webhook_blocks_ssrf_and_encrypts_and_hides_secret(): void
    {
        $tenant = $this->createTenant('webhook-sec');
        $owner = $this->createUser($tenant, 'organization');
        Sanctum::actingAs($owner);

        foreach ([
            'http://example.com/hook',
            'https://localhost/hook',
            'https://127.0.0.1/hook',
            'https://169.254.169.254/latest/meta-data',
            'https://10.0.0.5/internal',
        ] as $unsafeUrl) {
            $this->postJson('/api/v1/subscriptions/webhooks', [
                'name' => 'Unsafe',
                'channel' => 'custom',
                'endpoint_url' => $unsafeUrl,
            ])->assertStatus(422)->assertJsonPath('code', 'UNSAFE_WEBHOOK_URL');
        }

        $createRes = $this->postJson('/api/v1/subscriptions/webhooks', [
            'name' => 'Safe Hook',
            'channel' => 'custom',
            'endpoint_url' => 'https://hooks.slack.com/services/T000/B000/SECRET_TOKEN',
        ])->assertCreated();

        $this->assertNull($createRes->json('data.secret_key'));
        $createRes->assertJsonPath('data.has_secret', true);

        $listRes = $this->getJson('/api/v1/subscriptions/webhooks')->assertOk();
        $this->assertNull($listRes->json('data.0.secret_key'));
        $listRes->assertJsonPath('data.0.has_secret', true);
        $listRes->assertJsonPath('data.0.endpoint_url', 'https://hooks.slack.com/***');

        $row = DB::table('saas_subscription_webhooks')->where('uuid', $createRes->json('data.uuid'))->first();
        $this->assertNotNull($row);
        $this->assertStringStartsWith('whsec_', Crypt::decryptString($row->secret_key));
    }

    public function test_platform_billing_verifies_amount_currency_merchant_and_applies_payment_once(): void
    {
        $tenant = $this->createTenant('billing-org', 'free_personal');
        $planId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Pro Plan',
            'slug' => 'pro-plan',
            'price' => 30.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $provider = PaymentProviderAccount::create([
            'name' => 'Bakong Prod',
            'provider' => 'bakong_khqr',
            'merchant_id' => 'MERCHANT_001',
            'environment' => 'production',
            'api_base_url' => 'https://api-bakong.nbc.gov.kh',
            'api_key_encrypted' => Crypt::encryptString('secret_provider_key'),
            'is_active' => true,
        ]);

        /** @var PlatformSubscriptionPaymentService $billing */
        $billing = app(PlatformSubscriptionPaymentService::class);
        $checkout = $billing->initiateCheckout($tenant, $planId, $provider);
        $payment = $checkout['payment'];
        $subId = $checkout['tenant_subscription_id'];

        // Pending payment does NOT grant active access
        $this->assertSame('pending', DB::table('tenant_subscriptions')->where('id', $subId)->value('status'));

        // Wrong merchant rejected
        $wrongMerchant = $billing->processWebhookEvent($provider, 'evt_wrong_merchant', 'payment.paid', [
            'merchant_id' => 'EVIL_MERCHANT',
            'merchant_reference' => $payment->merchant_reference,
            'status' => 'paid',
            'paid_amount' => 30.00,
            'paid_currency' => 'USD',
        ]);
        $this->assertFalse($wrongMerchant['applied']);
        $this->assertSame('pending', DB::table('tenant_subscriptions')->where('id', $subId)->value('status'));

        // Wrong amount rejected
        $wrongAmount = $billing->processWebhookEvent($provider, 'evt_wrong_amt', 'payment.paid', [
            'merchant_id' => 'MERCHANT_001',
            'merchant_reference' => $payment->merchant_reference,
            'status' => 'paid',
            'paid_amount' => 1.00,
            'paid_currency' => 'USD',
        ]);
        $this->assertFalse($wrongAmount['applied']);
        $this->assertSame('mismatch', $wrongAmount['payment_status']);

        // Valid verified payment activates subscription
        $verified = $billing->processWebhookEvent($provider, 'evt_valid_1', 'payment.paid', [
            'merchant_id' => 'MERCHANT_001',
            'merchant_reference' => $payment->merchant_reference,
            'tran_id' => 'TRAN_999',
            'status' => 'paid',
            'paid_amount' => 30.00,
            'paid_currency' => 'USD',
        ]);
        $this->assertTrue($verified['applied']);
        $this->assertSame('active', DB::table('tenant_subscriptions')->where('id', $subId)->value('status'));

        // Duplicate event ID & replay with new event ID both do NOT re-apply
        $dupEvent = $billing->processWebhookEvent($provider, 'evt_valid_1', 'payment.paid', [
            'merchant_id' => 'MERCHANT_001',
            'merchant_reference' => $payment->merchant_reference,
            'tran_id' => 'TRAN_999',
            'status' => 'paid',
            'paid_amount' => 30.00,
            'paid_currency' => 'USD',
        ]);
        $this->assertFalse($dupEvent['applied']);
        $this->assertSame('duplicate', $dupEvent['status']);

        $replayNewId = $billing->processWebhookEvent($provider, 'evt_valid_2', 'payment.paid', [
            'merchant_id' => 'MERCHANT_001',
            'merchant_reference' => $payment->merchant_reference,
            'tran_id' => 'TRAN_999',
            'status' => 'paid',
            'paid_amount' => 30.00,
            'paid_currency' => 'USD',
        ]);
        $this->assertFalse($replayNewId['applied']);
        $this->assertSame('already_applied', $replayNewId['status']);

        $this->assertSame(
            1,
            SubscriptionBillingEvent::where('tenant_subscription_id', $subId)
                ->where('event_type', 'payment_applied')
                ->count()
        );
    }

    public function test_platform_billing_http_checkout_signed_webhook_entitlements_and_provider_secret_hiding(): void
    {
        config(['billing.allow_simulated_provider' => true]);
        $secret = 'codebridge-test-only-secret';
        $tenant = $this->createTenant('http-billing', 'free_personal');
        $owner = $this->createUser($tenant, 'organization');
        $tenantScopedSuperAdmin = $this->createUser($tenant, 'super_admin');
        $superAdmin = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => null,
            'name' => 'Platform Super Admin',
            'email' => 'plat-super-'.Str::random(6).'@example.com',
            'password' => bcrypt('Password123!'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $planId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Basic POS',
            'slug' => 'basic-pos',
            'price' => 30.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'max_outlets' => 2,
            'max_registers' => 4,
            'max_users' => 10,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('platform_modules')->updateOrInsert(
            ['id' => 'inventory-suite'],
            ['name' => 'Inventory', 'category' => 'operations', 'description' => 'Inventory management', 'icon' => 'Package', 'href' => '/inventory', 'is_active' => true, 'is_core' => false, 'created_at' => now(), 'updated_at' => now()]
        );
        DB::table('subscription_plan_modules')->insert([
            'plan_id' => $planId,
            'module_id' => 'inventory-suite',
        ]);

        // Tenant-scoped super_admin is rejected from platform provider creation
        Sanctum::actingAs($tenantScopedSuperAdmin);
        $this->postJson('/api/v1/super-admin/billing/providers', [
            'name' => 'Blocked Provider',
            'provider' => 'stripe',
            'merchant_id' => 'acct_123',
            'environment' => 'production',
            'api_base_url' => 'https://api.stripe.com',
            'api_key' => 'whsec_super_secret_key_123',
        ])->assertStatus(403);

        // Platform super_admin without fresh step-up grant_token is rejected
        Sanctum::actingAs($superAdmin);
        $this->withHeader('X-Session-Id', 'sess_billing_1')
            ->postJson('/api/v1/super-admin/billing/providers', [
                'name' => 'Stripe Prod',
                'provider' => 'stripe',
                'merchant_id' => 'acct_123',
                'environment' => 'production',
                'api_base_url' => 'https://api.stripe.com',
                'api_key' => 'whsec_super_secret_key_123',
            ])->assertStatus(403)->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');

        // Platform super_admin with valid step-up grant_token succeeds; secret must NOT be returned
        $grantToken = app(PasskeyService::class)
            ->createReauthGrant($superAdmin, 'sess_billing_1', 'billing_admin', 600);
        $providerRes = $this->withHeader('X-Session-Id', 'sess_billing_1')
            ->postJson('/api/v1/super-admin/billing/providers', [
                'name' => 'CodeBridge Simulator',
                'provider' => 'simulated',
                'merchant_id' => 'acct_123',
                'environment' => 'sandbox',
                'api_base_url' => 'https://payments.example.test',
                'api_key' => $secret,
                'grant_token' => $grantToken,
            ])->assertCreated();

        $this->assertNull($providerRes->json('data.api_key_encrypted'));
        $providerId = $providerRes->json('data.id');
        $providerUuid = $providerRes->json('data.uuid');

        // Tenant initiates checkout; pending payment does not allow enabling paid modules
        Sanctum::actingAs($owner);
        config(['billing.allow_simulated_provider' => false]);
        $this->postJson('/api/v1/billing/checkout', ['plan_id' => $planId, 'provider_account_id' => $providerId])->assertUnprocessable();
        config(['billing.allow_simulated_provider' => true]);
        $checkoutRes = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $planId,
            'provider_account_id' => $providerId,
        ])->assertCreated();

        $merchantRef = $checkoutRes->json('data.payment.merchant_reference');
        $this->putJson('/api/v1/tenants/modules', ['modules' => ['inventory-suite']])->assertStatus(403);
        Sanctum::actingAs($this->createUser($this->createTenant('different-workspace', 'free_personal'), 'organization'));
        $this->getJson('/api/v1/billing/payments')->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($owner);

        // Unsigned / forged webhook rejected with 401
        $webhookPayload = [
            'event_id' => 'evt_hmac_1',
            'event_type' => 'payment.paid',
            'merchant_id' => 'acct_123',
            'merchant_reference' => $merchantRef,
            'tran_id' => 'ch_123',
            'status' => 'paid',
            'paid_amount' => 30.00,
            'paid_currency' => 'USD',
        ];
        $this->postJson("/api/v1/billing/webhooks/{$providerUuid}", $webhookPayload)
            ->assertStatus(401)
            ->assertJsonPath('code', 'INVALID_WEBHOOK_SIGNATURE');

        $mismatched = array_replace($webhookPayload, ['paid_amount' => '30USD']);
        $this->withHeader('X-Signature', 'sha256='.hash_hmac('sha256', json_encode($mismatched), $secret))
            ->postJson("/api/v1/billing/webhooks/{$providerUuid}", $mismatched)
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.applied', false);

        // Signed redelivery is checked again. Payment cannot remove an administrative suspension.
        $tenant->update(['status' => 'suspended']);
        $webhookPayload['metadata'] = ['access_token' => 'must-not-be-stored'];
        $rawBody = json_encode($webhookPayload);
        $sig = 'sha256='.hash_hmac('sha256', (string) $rawBody, $secret);
        $this->withHeaders(['X-Signature' => $sig])
            ->postJson("/api/v1/billing/webhooks/{$providerUuid}?paid_amount=999.00", $webhookPayload)
            ->assertOk()
            ->assertJsonPath('data.applied', true);

        $this->withHeader('X-Signature', $sig)->postJson("/api/v1/billing/webhooks/{$providerUuid}", $webhookPayload)
            ->assertOk()->assertJsonPath('data.status', 'duplicate')->assertJsonPath('data.applied', false);
        $this->assertSame('suspended', $tenant->fresh()->status);
        $this->assertStringNotContainsString('must-not-be-stored', DB::table('platform_delivery_logs')->first()->sanitized_payload);

        $this->assertTrue(
            DB::table('tenant_modules')
                ->where('tenant_id', $tenant->id)
                ->where('module_id', 'inventory-suite')
                ->where('is_active', true)
                ->exists()
        );
        $this->assertSame(2, (int) $tenant->fresh()->max_outlets);

        // Refund webhook revokes paid module entitlements and cancels subscription
        $refundPayload = [
            'event_id' => 'evt_hmac_refund_1',
            'event_type' => 'payment.refunded',
            'merchant_id' => 'acct_123',
            'merchant_reference' => $merchantRef,
            'tran_id' => 'ch_123',
            'status' => 'refunded',
        ];
        $refundRaw = json_encode($refundPayload);
        $refundSig = 'sha256='.hash_hmac('sha256', (string) $refundRaw, $secret);
        $this->withHeaders(['X-Signature' => $refundSig])
            ->postJson("/api/v1/billing/webhooks/{$providerUuid}", $refundPayload)
            ->assertOk()
            ->assertJsonPath('data.revoked', true);

        $this->assertFalse(
            DB::table('tenant_modules')
                ->where('tenant_id', $tenant->id)
                ->where('module_id', 'inventory-suite')
                ->where('is_active', true)
                ->exists()
        );

        Sanctum::actingAs($superAdmin);
        $grantToken = app(PasskeyService::class)->createReauthGrant($superAdmin, 'sess_billing_1', 'billing_admin', 600);
        $this->withHeader('X-Session-Id', 'sess_billing_1')
            ->patchJson("/api/v1/super-admin/billing/providers/{$providerUuid}", [
                'is_active' => false,
                'api_key' => 'rotated-test-only-secret',
                'grant_token' => $grantToken,
            ])->assertOk()->assertJsonPath('data.is_active', false)->assertJsonMissingPath('data.api_key_encrypted');
        $this->assertSame('rotated-test-only-secret', Crypt::decryptString(PaymentProviderAccount::findOrFail($providerId)->api_key_encrypted));
    }

    public function test_billing_reconciliation_expires_pending_and_applies_grace_period_without_deleting_data(): void
    {
        $tenant = $this->createTenant('reconcile-org', 'business_runner');
        $provider = PaymentProviderAccount::create([
            'name' => 'ABA PayWay',
            'provider' => 'aba_payway',
            'merchant_id' => 'ABA_001',
            'environment' => 'sandbox',
            'api_base_url' => 'https://checkout-sandbox.payway.com.kh',
            'api_key_encrypted' => Crypt::encryptString('aba_secret_key_123'),
            'is_active' => true,
        ]);

        $planId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Business Plan',
            'slug' => 'business-plan',
            'price' => 50.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /** @var PlatformSubscriptionPaymentService $billing */
        $billing = app(PlatformSubscriptionPaymentService::class);
        $checkout = $billing->initiateCheckout($tenant, $planId, $provider);

        // Age pending payment past expires_at
        DB::table('subscription_payments')
            ->where('id', $checkout['payment']->id)
            ->update(['expires_at' => now()->subMinute()]);

        // Create an expired active subscription (within grace) and a past_due subscription (past grace)
        $graceSubId = DB::table('tenant_subscriptions')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'plan_id' => $planId,
            'plan_name' => 'business-plan',
            'status' => 'active',
            'agreed_price' => 50.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subMonth(),
            'expires_at' => now()->subDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $suspendSubId = DB::table('tenant_subscriptions')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'plan_id' => $planId,
            'plan_name' => 'business-plan',
            'status' => 'past_due',
            'agreed_price' => 50.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subMonths(2),
            'expires_at' => now()->subDays(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('billing:reconcile-subscriptions --grace-days=7')->assertExitCode(0);

        $this->assertSame('expired', DB::table('subscription_payments')->where('id', $checkout['payment']->id)->value('status'));
        $this->assertSame('expired', DB::table('tenant_subscriptions')->where('id', $checkout['tenant_subscription_id'])->value('status'));
        $this->assertSame('past_due', DB::table('tenant_subscriptions')->where('id', $graceSubId)->value('status'));
        $this->assertSame('suspended', DB::table('tenant_subscriptions')->where('id', $suspendSubId)->value('status'));
    }

    public function test_khqr_matching_prevents_duplicates_and_quota_enforced_on_csv_shadow_it_and_reactivation(): void
    {
        $freeTenant = $this->createTenant('quota-paths', 'free_personal');
        $otherTenant = $this->createTenant('other-owner', 'business_runner');
        $owner = $this->createUser($freeTenant, 'organization');
        $foreignOutlet = Outlet::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $otherTenant->id,
            'name' => 'Other Outlet',
            'code' => 'OTH-01',
            'is_active' => true,
        ]);
        $foreignSub = SaasSubscription::create([
            'tenant_id' => $otherTenant->id,
            'name' => 'Foreign Sub',
            'category' => 'Productivity',
            'amount' => 20,
            'currency' => 'USD',
            'billing_interval' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_renewal_date' => now()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        for ($i = 1; $i <= 4; $i++) {
            SaasSubscription::create([
                'tenant_id' => $freeTenant->id,
                'name' => "Active {$i}",
                'category' => 'Productivity',
                'amount' => 10,
                'currency' => 'USD',
                'billing_interval' => 'monthly',
                'start_date' => now()->toDateString(),
                'next_renewal_date' => now()->addMonth()->toDateString(),
                'status' => 'active',
            ]);
        }
        $pausedSub = SaasSubscription::create([
            'tenant_id' => $freeTenant->id,
            'name' => 'Paused Tool',
            'category' => 'Productivity',
            'amount' => 10,
            'currency' => 'USD',
            'billing_interval' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_renewal_date' => now()->addMonth()->toDateString(),
            'status' => 'paused',
        ]);

        Sanctum::actingAs($owner);

        // Foreign outlet on update and foreign subscription on virtual card are rejected
        $this->putJson("/api/v1/subscriptions/{$pausedSub->uuid}", ['outlet_id' => $foreignOutlet->id])->assertStatus(422);
        $this->postJson('/api/v1/subscriptions/payments/virtual-card', [
            'vendor_name' => 'Foreign',
            'monthly_cap' => 50,
            'saas_subscription_id' => $foreignSub->id,
        ])->assertStatus(422);

        // KHQR match records pending_verification and blocks duplicate md5
        $this->postJson('/api/v1/subscriptions/payments/khqr-match', [
            'subscription_id' => $pausedSub->uuid,
            'khqr_md5' => 'unique_md5_hash_001',
            'paid_amount' => 10,
            'currency' => 'USD',
        ])->assertCreated()->assertJsonPath('data.status', 'pending_verification');

        $this->postJson('/api/v1/subscriptions/payments/khqr-match', [
            'subscription_id' => $pausedSub->uuid,
            'khqr_md5' => 'unique_md5_hash_001',
            'paid_amount' => 10,
            'currency' => 'USD',
        ])->assertStatus(409)->assertJsonPath('code', 'DUPLICATE_KHQR_REFERENCE');

        // CSV import adding 2 rows (4 + 2 = 6 > 5) is blocked
        $this->postJson('/api/v1/subscriptions/import/csv', [
            'rows' => [
                ['name' => 'Tool A', 'amount' => 12, 'billing_interval' => 'monthly'],
                ['name' => 'Tool B', 'amount' => 15, 'billing_interval' => 'monthly'],
            ],
        ])->assertStatus(402)->assertJsonPath('code', 'SUBSCRIPTION_QUOTA_REACHED');

        // Reactivate paused -> 5 active total (allowed), then Shadow IT approve -> 6th (blocked)
        $this->putJson("/api/v1/subscriptions/{$pausedSub->uuid}", ['status' => 'active'])->assertOk();
        $shadowUuid = $this->postJson('/api/v1/subscriptions/shadow-it/resolve', [
            'action' => 'report',
            'tool_name' => 'Extra Tool',
            'monthly_estimated_spend' => 15,
        ])->assertCreated()->json('data.uuid');

        $this->postJson('/api/v1/subscriptions/shadow-it/resolve', [
            'action' => 'approve',
            'uuid' => $shadowUuid,
        ])->assertStatus(402)->assertJsonPath('code', 'SUBSCRIPTION_QUOTA_REACHED');
    }

    public function test_store_update_policy_allowlist_and_cross_tenant_protection(): void
    {
        $tenantA = $this->createTenant('policy-a');
        $tenantB = $this->createTenant('policy-b');
        $adminA = $this->createUser($tenantA, 'organization');
        $adminB = $this->createUser($tenantB, 'organization');
        $cashierA = $this->createUser($tenantA, 'cashier');

        // Unauthenticated POST/PATCH returns 401
        $this->postJson('/api/v1/subscriptions', ['name' => 'NoAuth'])->assertStatus(401);
        $this->patchJson('/api/v1/subscriptions/fake-uuid', ['name' => 'NoAuth'])->assertStatus(401);

        // Policy denies cashier
        $this->assertFalse($cashierA->can('viewAny', SaasSubscription::class));
        $this->assertFalse($cashierA->can('create', SaasSubscription::class));

        // Tenant A creates with explicit status => 'active' (regression check for store() bug)
        Sanctum::actingAs($adminA);
        $created = $this->postJson('/api/v1/subscriptions', [
            'name' => 'Notion',
            'amount' => 10,
            'billing_interval' => 'monthly',
            'start_date' => now()->toDateString(),
            'status' => 'active',
        ])->assertCreated();

        $subUuidA = $created->json('data.uuid');
        $subA = SaasSubscription::where('uuid', $subUuidA)->firstOrFail();

        // Policy allows owner of Tenant A, denies owner of Tenant B
        $this->assertTrue($adminA->can('view', $subA));
        $this->assertTrue($adminA->can('update', $subA));
        $this->assertFalse($adminB->can('view', $subA));
        $this->assertFalse($adminB->can('update', $subA));

        // Forged ownership/payment/plan fields are rejected with 422
        $this->postJson('/api/v1/subscriptions', [
            'name' => 'Forged',
            'amount' => 0.01,
            'billing_interval' => 'monthly',
            'start_date' => now()->toDateString(),
            'tenant_id' => $tenantB->id,
            'plan' => 'enterprise',
            'is_paid' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['tenant_id', 'plan', 'is_paid']);

        $this->patchJson("/api/v1/subscriptions/{$subUuidA}", [
            'name' => 'Forged Update',
            'plan_id' => 999,
        ])->assertStatus(422)->assertJsonValidationErrors(['plan_id']);

        // Tenant B cannot PATCH Tenant A's record
        Sanctum::actingAs($adminB);
        $this->patchJson("/api/v1/subscriptions/{$subUuidA}", [
            'name' => 'Hijacked',
        ])->assertStatus(404);

        $this->assertSame('Notion', $subA->fresh()->name);
    }

    public function test_switching_plan_via_checkout_updates_tier_and_supersedes_previous_subscription(): void
    {
        $tenant = $this->createTenant('switch-plan', 'free_personal');
        $owner = $this->createUser($tenant, 'organization');

        $proPlanId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Pro Plan',
            'slug' => 'pro-plan',
            'price' => 30.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'features_json' => json_encode(['tier_code' => 'pro']),
            'max_outlets' => 5,
            'max_registers' => 10,
            'max_users' => 25,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $oldSubId = DB::table('tenant_subscriptions')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'plan_name' => 'free_personal',
            'status' => 'active',
            'agreed_price' => 0,
            'price' => 0,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDays(10),
            'expires_at' => now()->addDays(20),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $provider = PaymentProviderAccount::create([
            'name' => 'Bakong Switch',
            'provider' => 'bakong_khqr',
            'merchant_id' => 'M-SWITCH',
            'environment' => 'sandbox',
            'api_base_url' => 'https://bakong.test',
            'api_key_encrypted' => Crypt::encryptString('switch-secret-123'),
            'is_active' => true,
        ]);

        Sanctum::actingAs($owner);
        $checkout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $proPlanId,
            'provider_account_id' => $provider->id,
        ])->assertCreated();

        $merchantRef = $checkout->json('data.payment.merchant_reference');
        $payload = [
            'event_id' => 'evt_switch_pro_1',
            'event_type' => 'payment.succeeded',
            'merchant_id' => 'M-SWITCH',
            'merchant_reference' => $merchantRef,
            'tran_id' => 'TXN-SWITCH-1',
            'status' => 'paid',
            'paid_amount' => 30.00,
            'paid_currency' => 'USD',
        ];
        $sig = 'sha256='.hash_hmac('sha256', (string) json_encode($payload), 'switch-secret-123');

        $this->withHeaders(['X-Signature' => $sig])
            ->postJson("/api/v1/billing/webhooks/{$provider->uuid}", $payload)
            ->assertOk();

        $this->assertSame('pro', $tenant->fresh()->client_tier);
        $this->assertSame(5, (int) $tenant->fresh()->max_outlets);
        $this->assertSame('cancelled', DB::table('tenant_subscriptions')->where('id', $oldSubId)->value('status'));
        $this->assertSame(1, DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->where('status', 'active')->count());

        $payment = SubscriptionPayment::where('merchant_reference', $merchantRef)->firstOrFail();
        $originalExpiry = DB::table('tenant_subscriptions')->where('id', $payment->tenant_subscription_id)->value('expires_at');
        $actor = User::factory()->create(['role' => 'super_admin']);
        $billing = app(PlatformSubscriptionPaymentService::class);

        $this->travel(1)->day();
        $billing->manualOverridePayment($payment, 'paid', 'Confirm prior settlement', $actor);
        $this->assertSame($originalExpiry, DB::table('tenant_subscriptions')->where('id', $payment->tenant_subscription_id)->value('expires_at'));

        $billing->manualOverridePayment($payment, 'refunded', 'Refund approved by finance', $actor);
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertDatabaseHas('tenant_subscriptions', ['id' => $payment->tenant_subscription_id, 'status' => 'cancelled']);
    }
}

<?php

namespace Tests\Feature\Security;

use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
use App\Models\Billing\PlatformPromoRedemption;
use App\Models\Billing\SubscriptionPayment;
use App\Models\Organization\Outlet;
use App\Models\Organization\Tenant;
use App\Models\Organization\TenantSubscription;
use App\Models\Security\ApiClient;
use App\Models\Security\AuditLog;
use App\Models\System\PlatformDeliveryLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminOperationsApiTest extends TestCase
{
    use RefreshDatabase;

    private function createPlatformSuperAdmin(): User
    {
        return User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => null,
            'name' => 'Platform Super Admin',
            'email' => 'platform-sa-'.Str::random(6).'@codebridge.test',
            'password' => bcrypt('Password123!'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);
    }

    private function createTenant(string $name): Tenant
    {
        return Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(4),
            'status' => 'active',
            'client_tier' => 'business_runner',
        ]);
    }

    public function test_authorization_blocks_unauthenticated_non_admin_and_tenant_scoped_super_admin(): void
    {
        $this->getJson('/api/v1/super-admin/search?q=burger')->assertStatus(401);
        $this->getJson('/api/v1/super-admin/subscriptions/expiring')->assertStatus(401);
        $this->getJson('/api/v1/super-admin/promo-codes')->assertStatus(401);
        $this->getJson('/api/v1/super-admin/deliveries')->assertStatus(401);

        $tenant = $this->createTenant('Auth Check Cafe');
        $tenantAdmin = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Tenant Admin',
            'email' => 'admin-'.Str::random(6).'@example.com',
            'password' => bcrypt('Password123!'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        Sanctum::actingAs($tenantAdmin);
        $this->getJson('/api/v1/super-admin/search?q=cafe')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/subscriptions/expiring')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/promo-codes')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/deliveries')->assertStatus(403);

        // Tenant-scoped super_admin (via user_roles with tenant_id != null) must be denied platform-wide endpoints
        $tenantScopedSa = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Scoped SA',
            'email' => 'scoped-sa-'.Str::random(6).'@example.com',
            'password' => bcrypt('Password123!'),
            'role' => 'admin',
            'is_active' => true,
        ]);
        $scopedRoleId = DB::table('roles')->insertGetId([
            'tenant_id' => $tenant->id,
            'name' => 'Tenant Super Admin',
            'slug' => 'super_admin',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_roles')->insert([
            'user_id' => $tenantScopedSa->id,
            'role_id' => $scopedRoleId,
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($tenantScopedSa);
        $this->getJson('/api/v1/super-admin/search?q=cafe')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/subscriptions/expiring')->assertStatus(403);
        $this->postJson('/api/v1/super-admin/promo-codes', ['code' => 'FAIL10'])->assertStatus(403);
        $this->getJson('/api/v1/super-admin/deliveries')->assertStatus(403);
    }

    public function test_omni_search_returns_grouped_results_respects_limit_and_never_exposes_secrets(): void
    {
        $sa = $this->createPlatformSuperAdmin();
        $tenant = $this->createTenant('Lucky Burger');

        Outlet::create([
            'tenant_id' => $tenant->id,
            'name' => 'Lucky Burger - Phnom Penh',
            'code' => 'LB-PP-01',
            'is_active' => true,
        ]);

        User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Burger Manager',
            'email' => 'manager@luckyburger.kh',
            'password' => bcrypt('SecretPass123!'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        ApiClient::create([
            'name' => 'Lucky Burger POS App',
            'client_type' => 'pos_terminal',
            'client_key' => 'ck_secret_burger_key_do_not_leak',
            'is_active' => true,
        ]);

        Sanctum::actingAs($sa);

        $this->getJson('/api/v1/super-admin/search?q=a')->assertStatus(422);

        $res = $this->getJson('/api/v1/super-admin/search?q=burger&limit=5')
            ->assertOk()
            ->assertJsonPath('meta.query', 'burger')
            ->assertJsonPath('meta.limit_per_type', 5);

        $data = $res->json('data');
        $this->assertCount(1, $data['tenants']);
        $this->assertSame('Lucky Burger', $data['tenants'][0]['name']);
        $this->assertCount(1, $data['outlets']);
        $this->assertSame('Lucky Burger', $data['outlets'][0]['tenant_name']);
        $this->assertCount(1, $data['users']);
        $this->assertCount(1, $data['api_clients']);

        $raw = $res->getContent();
        $this->assertStringNotContainsString('ck_secret_burger_key_do_not_leak', $raw);
        $this->assertStringNotContainsString('SecretPass123!', $raw);
    }

    public function test_renewal_radar_and_grace_period_extension_with_audit_and_no_auto_pay(): void
    {
        $sa = $this->createPlatformSuperAdmin();
        $tenant7 = $this->createTenant('Seven Days Coffee');
        $tenant20 = $this->createTenant('Twenty Days Bakery');
        $tenantOverdue = $this->createTenant('Overdue Bistro');

        $sub7 = TenantSubscription::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant7->id,
            'plan_name' => 'Business',
            'status' => 'active',
            'agreed_price' => 30.00,
            'price' => 30.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDays(23),
            'expires_at' => now()->addDays(5),
        ]);

        TenantSubscription::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant20->id,
            'plan_name' => 'Business',
            'status' => 'active',
            'agreed_price' => 30.00,
            'price' => 30.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDays(10),
            'expires_at' => now()->addDays(20),
        ]);

        $subOverdue = TenantSubscription::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantOverdue->id,
            'plan_name' => 'Pro',
            'status' => 'past_due',
            'agreed_price' => 50.00,
            'price' => 50.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDays(35),
            'expires_at' => now()->subDays(3),
        ]);

        $provider = PaymentProviderAccount::create([
            'name' => 'ABA PayWay',
            'provider' => 'aba_payway',
            'merchant_id' => 'M-1',
            'environment' => 'sandbox',
            'api_base_url' => 'https://sandbox.payway.test',
            'api_key_encrypted' => Crypt::encryptString('secret-key-123456'),
            'is_active' => true,
        ]);

        $unpaidPayment = SubscriptionPayment::create([
            'tenant_subscription_id' => $subOverdue->id,
            'provider_account_id' => $provider->id,
            'merchant_reference' => 'CB-OVERDUE-1',
            'expected_amount' => 50.00,
            'expected_currency' => 'USD',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($sa);

        // 7-day window only includes sub7, while overdue includes subOverdue
        $res7 = $this->getJson('/api/v1/super-admin/subscriptions/expiring?within_days=7')
            ->assertOk()
            ->assertJsonPath('meta.within_days', 7)
            ->assertJsonPath('meta.expiring_count', 1)
            ->assertJsonPath('meta.overdue_count', 1);
        $this->assertSame($sub7->uuid, $res7->json('data.0.subscription_id'));
        $this->assertSame($subOverdue->uuid, $res7->json('overdue.0.subscription_id'));

        // 30-day window is inclusive (sub7 + sub20)
        $this->getJson('/api/v1/super-admin/subscriptions/expiring?within_days=30')
            ->assertOk()
            ->assertJsonPath('meta.expiring_count', 2);

        // Extending grace period requires reason and does NOT mark unpaid payment as paid
        $this->postJson("/api/v1/super-admin/subscriptions/{$subOverdue->uuid}/extend-grace-period", [
            'days' => 7,
        ])->assertStatus(422);

        $this->postJson("/api/v1/super-admin/subscriptions/{$subOverdue->uuid}/extend-grace-period", [
            'days' => 7,
            'reason' => 'Bank transfer delayed over weekend',
        ])->assertOk();

        $this->assertSame('pending', $unpaidPayment->fresh()->status);
        $this->assertNotNull($subOverdue->fresh()->grace_period_ends_at);
        $this->assertTrue(AuditLog::where('action', 'billing.grace_period_extended')->exists());

        $this->travel(5)->days();
        $this->artisan('billing:reconcile-subscriptions')->assertSuccessful();
        $this->assertSame('past_due', $subOverdue->fresh()->status);
        $this->assertSame('pending', $unpaidPayment->fresh()->status);
    }

    public function test_promo_codes_crud_checkout_discount_usage_limits_and_pending_safety(): void
    {
        $sa = $this->createPlatformSuperAdmin();
        $tenant1 = $this->createTenant('Promo Tenant One');
        $tenant2 = $this->createTenant('Promo Tenant Two');

        $planId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Business Plan',
            'slug' => 'business',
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

        $provider = PaymentProviderAccount::create([
            'name' => 'Bakong KHQR',
            'provider' => 'bakong_khqr',
            'merchant_id' => 'M-KHQR',
            'environment' => 'sandbox',
            'api_base_url' => 'https://bakong.test',
            'api_key_encrypted' => Crypt::encryptString('khqr-webhook-secret'),
            'is_active' => true,
        ]);

        Sanctum::actingAs($sa);

        $promoRes = $this->postJson('/api/v1/super-admin/promo-codes', [
            'code' => 'WELCOME10',
            'name' => 'Welcome 10% Off',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'max_total_uses' => 1,
            'max_uses_per_tenant' => 1,
            'applies_to_renewals' => false,
        ])->assertStatus(201);

        $promoUuid = $promoRes->json('data.uuid');
        $this->getJson("/api/v1/super-admin/promo-codes/{$promoUuid}")->assertOk();
        $this->patchJson("/api/v1/super-admin/promo-codes/{$promoUuid}", ['name' => 'Welcome 10% Promo'])->assertOk();

        // Tenant 1 initiates checkout with WELCOME10 -> 10% off $30.00 = $27.00, subscription remains pending
        $admin1 = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant1->id,
            'name' => 'Owner 1',
            'email' => 'owner1-'.Str::random(4).'@example.com',
            'password' => bcrypt('Password123!'),
            'role' => 'organization',
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin1);
        $checkoutRes = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $planId,
            'provider_account_id' => $provider->id,
            'promo_code' => 'WELCOME10',
        ])->assertStatus(201);

        $this->assertEquals(27.00, (float) $checkoutRes->json('data.payment.expected_amount'));
        $subId = (int) $checkoutRes->json('data.tenant_subscription_id');
        $this->assertSame('pending', DB::table('tenant_subscriptions')->where('id', $subId)->value('status'));

        // Tenant 2 cannot use WELCOME10 because max_total_uses = 1 was atomically reserved
        $admin2 = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant2->id,
            'name' => 'Owner 2',
            'email' => 'owner2-'.Str::random(4).'@example.com',
            'password' => bcrypt('Password123!'),
            'role' => 'organization',
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin2);
        $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $planId,
            'provider_account_id' => $provider->id,
            'promo_code' => 'WELCOME10',
        ])->assertStatus(422);

        $firstPaymentId = $checkoutRes->json('data.payment.id');
        DB::table('subscription_payments')->where('id', $firstPaymentId)->update(['expires_at' => now()->subMinute()]);
        $this->artisan('billing:reconcile-subscriptions')->assertSuccessful();
        $this->artisan('billing:reconcile-subscriptions')->assertSuccessful();
        $this->assertDatabaseHas('platform_promo_redemptions', ['subscription_payment_id' => $firstPaymentId, 'status' => 'released']);
        $this->assertDatabaseHas('platform_promo_codes', ['uuid' => $promoUuid, 'times_used' => 0]);

        Sanctum::actingAs($admin1);
        $checkoutRes = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $planId,
            'provider_account_id' => $provider->id,
            'promo_code' => 'WELCOME10',
        ])->assertCreated();

        // Verified webhook marks payment paid and promo redemption redeemed
        $merchantRef = $checkoutRes->json('data.payment.merchant_reference');
        $webhookArr = [
            'event_id' => 'evt_promo_paid_1',
            'event_type' => 'payment.succeeded',
            'merchant_id' => 'M-KHQR',
            'merchant_reference' => $merchantRef,
            'tran_id' => 'TXN-PROMO-1',
            'status' => 'paid',
            'paid_amount' => 27.00,
            'paid_currency' => 'USD',
        ];
        $sig = 'sha256='.hash_hmac('sha256', (string) json_encode($webhookArr), 'khqr-webhook-secret');

        $this->withHeaders(['X-Signature' => $sig])
            ->postJson("/api/v1/billing/webhooks/{$provider->uuid}", $webhookArr)
            ->assertOk();

        $redemption = PlatformPromoRedemption::where('subscription_payment_id', $checkoutRes->json('data.payment.id'))->first();
        $this->assertNotNull($redemption);
        $this->assertSame('redeemed', $redemption->status);
    }

    public function test_delivery_logs_and_safe_inbound_and_outbound_replay(): void
    {
        $sa = $this->createPlatformSuperAdmin();
        $tenant = $this->createTenant('Delivery Cafe');

        $planId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Starter',
            'slug' => 'starter',
            'price' => 20.00,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $provider = PaymentProviderAccount::create([
            'name' => 'ABA PayWay',
            'provider' => 'aba_payway',
            'merchant_id' => 'M-ABA',
            'environment' => 'sandbox',
            'api_base_url' => 'https://aba.test',
            'api_key_encrypted' => Crypt::encryptString('aba-secret-key'),
            'is_active' => true,
        ]);

        $owner = User::create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Owner',
            'email' => 'owner-del@example.com',
            'password' => bcrypt('Password123!'),
            'role' => 'organization',
            'is_active' => true,
        ]);

        Sanctum::actingAs($owner);
        $checkout = $this->postJson('/api/v1/billing/checkout', [
            'plan_id' => $planId,
            'provider_account_id' => $provider->id,
        ])->assertStatus(201);

        $merchantRef = $checkout->json('data.payment.merchant_reference');
        $webhookArr = [
            'event_id' => 'evt_aba_del_1',
            'event_type' => 'payment.succeeded',
            'merchant_id' => 'M-ABA',
            'merchant_reference' => $merchantRef,
            'tran_id' => 'TXN-ABA-1',
            'status' => 'paid',
            'paid_amount' => 20.00,
            'paid_currency' => 'USD',
        ];
        $sig = 'sha256='.hash_hmac('sha256', (string) json_encode($webhookArr), 'aba-secret-key');

        $this->withHeaders(['X-Signature' => $sig])
            ->postJson("/api/v1/billing/webhooks/{$provider->uuid}", $webhookArr)
            ->assertOk();

        // Create an unknown-status outbound Telegram delivery log
        $outboundLog = PlatformDeliveryLog::create([
            'tenant_id' => $tenant->id,
            'direction' => 'outbound',
            'provider' => 'telegram',
            'event_type' => 'subscription.expiring',
            'status' => 'unknown',
            'attempts' => 1,
            'latency_ms' => 5000,
            'destination_masked' => 'chat:***1234',
            'last_error' => 'Provider request timed out',
        ]);

        Sanctum::actingAs($sa);

        $listRes = $this->getJson('/api/v1/super-admin/deliveries?direction=inbound')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $inboundUuid = $listRes->json('data.0.uuid');
        $this->getJson("/api/v1/super-admin/deliveries/{$inboundUuid}")->assertOk();

        // Replaying an already-applied inbound webhook MUST NOT settle twice
        $this->postJson("/api/v1/super-admin/deliveries/{$inboundUuid}/replay")
            ->assertOk()
            ->assertJsonPath('data.replay_result.status', 'duplicate')
            ->assertJsonPath('data.replay_result.applied', false);

        // An unverified outbound delivery must remain unchanged.
        $this->postJson("/api/v1/super-admin/deliveries/{$outboundLog->uuid}/replay")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'REPLAY_REQUIRES_MANUAL_INVESTIGATION');
        $this->assertSame('unknown', $outboundLog->fresh()->status);
        $this->assertSame(1, $outboundLog->fresh()->attempts);

        $this->assertSame(1, AuditLog::where('action', 'system.delivery_replayed')->count());
    }

    public function test_billing_reminders_deliver_once_and_failed_current_reminders_can_be_retried(): void
    {
        $this->freezeSecond();
        $admin = $this->createPlatformSuperAdmin();
        $tenant = $this->createTenant('Renewal Cafe');
        $expiresAt = now()->addDays(3)->toDateTimeString();
        $subscriptionId = DB::table('tenant_subscriptions')->insertGetId([
            'tenant_id' => $tenant->id, 'status' => 'active', 'expires_at' => $expiresAt,
        ]);

        $this->artisan('billing:reconcile-subscriptions')->assertSuccessful();
        $this->artisan('billing:reconcile-subscriptions')->assertSuccessful();
        $this->assertSame(1, DB::table('user_notifications')->where('tenant_id', $tenant->id)->where('category', 'billing')->count());

        $failed = PlatformDeliveryLog::create([
            'tenant_id' => $tenant->id,
            'direction' => 'outbound',
            'provider' => 'in_app',
            'event_type' => 'billing.subscription_renewal',
            'status' => 'failed',
            'attempts' => 1,
            'source_table' => 'tenant_subscriptions',
            'source_id' => $subscriptionId,
            'sanitized_payload' => ['expires_at' => $expiresAt],
        ]);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/super-admin/deliveries/{$failed->uuid}/replay")
            ->assertOk()->assertJsonPath('data.delivery.status', 'replayed')->assertJsonPath('data.delivery.attempts', 2);
        $this->postJson("/api/v1/super-admin/deliveries/{$failed->uuid}/replay")->assertUnprocessable();
        $this->assertSame(2, DB::table('user_notifications')->where('tenant_id', $tenant->id)->where('category', 'billing')->count());
    }

    public function test_omni_search_and_deliveries_aggregate_operations_service_via_internal_http(): void
    {
        $sa = $this->createPlatformSuperAdmin();
        config([
            'services.internal.operations_url' => 'https://operations.internal.test/api/v1',
            'services.internal.token' => 'test-internal-token',
        ]);

        Http::fake([
            'https://operations.internal.test/api/v1/internal/search*' => Http::response([
                'status' => 'success',
                'data' => [
                    'pos_invoices' => [
                        [
                            'id' => '99',
                            'numeric_id' => 99,
                            'invoice_number' => 'REC-POS-777',
                            'amount' => 45.00,
                            'currency' => 'USD',
                            'status' => 'completed',
                            'tenant_id' => 1,
                            'source' => 'operations-service',
                        ],
                    ],
                ],
            ], 200),
            'https://operations.internal.test/api/v1/internal/deliveries/55/replay' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'ops-55',
                    'status' => 'replayed',
                    'applied' => true,
                ],
            ], 200),
            'https://operations.internal.test/api/v1/internal/deliveries*' => Http::response([
                'status' => 'success',
                'data' => [
                    [
                        'id' => 'ops-55',
                        'source_service' => 'operations-service',
                        'direction' => 'inbound',
                        'provider' => 'bakong_khqr',
                        'event_type' => 'khqr.paid',
                        'status' => 'failed',
                        'attempts' => 1,
                    ],
                ],
            ], 200),
        ]);

        Sanctum::actingAs($sa);

        $this->getJson('/api/v1/super-admin/search?q=REC-POS-777')
            ->assertOk()
            ->assertJsonPath('data.invoices.0.invoice_number', 'REC-POS-777')
            ->assertJsonPath('data.invoices.0.source', 'operations-service');

        $this->getJson('/api/v1/super-admin/deliveries')
            ->assertOk()
            ->assertJsonPath('operations_deliveries.0.id', 'ops-55')
            ->assertJsonPath('meta.operations_total', 1);

        $this->postJson('/api/v1/super-admin/deliveries/ops-55/replay')
            ->assertOk()
            ->assertJsonPath('data.id', 'ops-55')
            ->assertJsonPath('data.status', 'replayed');
    }
}

<?php

namespace Tests\Feature\Billing;

use App\Models\Auth\User;
use App\Models\Billing\PaymentProviderAccount;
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

class SubscriptionRefundRequestTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private User $cashier;

    private User $superAdmin;

    private PaymentProviderAccount $provider;

    private int $businessFamilyId;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-31 09:00:00', 'UTC'));

        $this->tenant = Tenant::create([
            'name' => 'Refund Shop',
            'slug' => 'refund-shop',
            'status' => 'active',
        ]);

        $this->owner = User::create([
            'name' => 'Shop Owner',
            'email' => 'owner@refund.test',
            'password' => Hash::make('Password123!'),
            'role' => 'organization',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);

        $this->cashier = User::create([
            'name' => 'Shop Cashier',
            'email' => 'cashier@refund.test',
            'password' => Hash::make('Password123!'),
            'role' => 'cashier',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);

        $this->superAdmin = User::create([
            'name' => 'Platform Admin',
            'email' => 'super@refund.test',
            'password' => Hash::make('Password123!'),
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);

        $this->provider = PaymentProviderAccount::create([
            'uuid' => (string) Str::uuid(),
            'provider' => 'bakong_khqr',
            'name' => 'Sandbox KHQR',
            'environment' => 'sandbox',
            'merchant_id' => 'M-REFUND',
            'api_base_url' => 'https://sandbox.bakong.nbc.gov.kh',
            'api_key_encrypted' => 'sandbox_key_123',
            'webhook_secret_encrypted' => 'test_secret_123',
            'is_active' => true,
        ]);

        DB::table('platform_modules')->updateOrInsert(
            ['id' => 'pos-management'],
            [
                'name' => 'POS Management',
                'description' => 'POS',
                'category' => 'operations',
                'icon' => 'pos',
                'href' => '/pos',
                'is_active' => true,
                'is_core' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $this->businessFamilyId = DB::table('subscription_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Business Family',
            'slug' => 'business-family',
            'plan_type' => 'family',
            'billing_cycle' => 'monthly',
            'currency' => 'USD',
            'price' => 39.00,
            'grace_period_days' => 14,
            'max_outlets' => 5,
            'max_registers' => 10,
            'max_users' => 25,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_full_refund_request_and_super_admin_approval_revokes_access_immediately(): void
    {
        $service = app(PlatformSubscriptionPaymentService::class);
        $entitlements = app(ModuleEntitlementService::class);

        $checkout = $service->initiateCheckout($this->tenant, $this->businessFamilyId, $this->provider, $this->owner->id, null, 'annual');
        $service->manualOverridePayment($checkout['payment'], 'paid', 'Paid $390', $this->owner);
        $paymentUuid = $checkout['payment']->uuid;

        $this->assertTrue($entitlements->checkAccess('pos-management', $this->tenant->id)['allowed']);

        // Cashier forbidden
        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/v1/billing/payments/{$paymentUuid}/refund-request", [
            'reason' => 'accidental_purchase',
        ])->assertStatus(403);

        // Owner requests full refund within 14 days
        Sanctum::actingAs($this->owner);
        $createRes = $this->postJson("/api/v1/billing/payments/{$paymentUuid}/refund-request", [
            'refund_type' => 'full',
            'reason' => 'accidental_purchase',
            'details' => 'Purchased annual by mistake.',
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.refund_type', 'full')
            ->assertJsonPath('data.requested_amount', '390.00');

        $reqUuid = $createRes->json('data.uuid');

        // Duplicate pending request blocked
        $this->postJson("/api/v1/billing/payments/{$paymentUuid}/refund-request", [
            'reason' => 'accidental_purchase',
        ])->assertStatus(422);

        // Super Admin lists & approves full refund with provider reference
        Sanctum::actingAs($this->superAdmin);
        $this->getJson('/api/v1/super-admin/billing/refund-requests?status=pending')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $approveRes = $this->postJson("/api/v1/super-admin/billing/refund-requests/{$reqUuid}/review", [
            'approve' => true,
            'provider_reference' => 'BAKONG-REF-998877',
            'admin_notes' => 'Full refund transferred.',
        ]);
        $approveRes->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_amount', '390.00')
            ->assertJsonPath('data.provider_reference', 'BAKONG-REF-998877');

        // Payment marked refunded, subscription cancelled, access immediately revoked
        $this->assertDatabaseHas('subscription_payments', ['uuid' => $paymentUuid, 'status' => 'refunded']);
        $this->assertDatabaseHas('tenant_subscriptions', ['id' => $checkout['tenant_subscription_id'], 'status' => 'cancelled']);
        $this->assertFalse($entitlements->checkAccess('pos-management', $this->tenant->id)['allowed']);
    }

    public function test_partial_refund_keeps_access_active_and_past_14_days_is_rejected(): void
    {
        $service = app(PlatformSubscriptionPaymentService::class);
        $entitlements = app(ModuleEntitlementService::class);

        $checkout = $service->initiateCheckout($this->tenant, $this->businessFamilyId, $this->provider, $this->owner->id, null, 'annual');
        $service->manualOverridePayment($checkout['payment'], 'paid', 'Paid $390', $this->owner);
        $paymentUuid = $checkout['payment']->uuid;

        // Owner requests partial refund ($100) within 14 days
        Sanctum::actingAs($this->owner);
        $req = $this->postJson("/api/v1/billing/payments/{$paymentUuid}/refund-request", [
            'refund_type' => 'partial',
            'requested_amount' => 100.00,
            'reason' => 'technical_issues',
        ])->assertStatus(201);

        $reqUuid = $req->json('data.uuid');

        // Super Admin approves partial refund without revoking access
        Sanctum::actingAs($this->superAdmin);
        $this->postJson("/api/v1/super-admin/billing/refund-requests/{$reqUuid}/review", [
            'approve' => true,
            'approved_amount' => 100.00,
            'provider_reference' => 'ABA-PARTIAL-555',
            'revoke_access' => false,
        ])->assertOk()
            ->assertJsonPath('data.refund_type', 'partial')
            ->assertJsonPath('data.approved_amount', '100.00');

        // Subscription & module access stay active
        $this->assertDatabaseHas('tenant_subscriptions', ['id' => $checkout['tenant_subscription_id'], 'status' => 'active']);
        $this->assertTrue($entitlements->checkAccess('pos-management', $this->tenant->id)['allowed']);

        // After 15 days, new refund requests are blocked by 14-day window
        Carbon::setTestNow(Carbon::parse('2027-01-16 09:00:00', 'UTC'));
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/billing/payments/{$paymentUuid}/refund-request", [
            'reason' => 'other',
        ])->assertStatus(422);
    }
}

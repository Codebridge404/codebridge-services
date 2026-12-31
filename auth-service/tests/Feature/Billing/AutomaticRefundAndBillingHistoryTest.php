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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AutomaticRefundAndBillingHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private PaymentProviderAccount $provider;

    private int $starterPlanId;

    private int $proPlanId;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-31 09:00:00', 'UTC'));

        $this->tenant = Tenant::create([
            'name' => 'Sok Billing Org',
            'slug' => 'sok-billing-org',
            'status' => 'active',
        ]);

        $this->owner = User::create([
            'name' => 'Sok Owner',
            'email' => 'owner@sokbilling.test',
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
            'merchant_id' => 'M-AUTO-REF',
            'api_base_url' => 'https://sandbox.bakong.nbc.gov.kh',
            'api_key_encrypted' => 'sandbox_key_123',
            'webhook_secret_encrypted' => 'test_secret_123',
            'is_active' => true,
        ]);

        $this->starterPlanId = DB::table('subscription_plans')->insertGetId([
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

        $this->proPlanId = DB::table('subscription_plans')->insertGetId([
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_auto_refund_on_cancel_prorated_preview_billing_summary_history_and_withdraw(): void
    {
        $service = app(PlatformSubscriptionPaymentService::class);

        // 1. Buy Starter Annual ($190) then upgrade to Professional Annual ($790 - $190 = $600)
        $c1 = $service->initiateCheckout($this->tenant, $this->starterPlanId, $this->provider, $this->owner->id, null, 'annual');
        $service->manualOverridePayment($c1['payment'], 'paid', 'Paid Starter $190', $this->owner);

        $c2 = $service->initiateCheckout($this->tenant, $this->proPlanId, $this->provider, $this->owner->id, null, 'annual');
        $service->manualOverridePayment($c2['payment'], 'paid', 'Paid Upgrade $600', $this->owner);

        $proSub = DB::table('tenant_subscriptions')->find($c2['tenant_subscription_id']);

        // Advance 3 months (approx 25% used)
        Carbon::setTestNow(Carbon::parse('2027-03-31 09:00:00', 'UTC'));

        Sanctum::actingAs($this->owner);

        // 2. Server-calculated prorated refund preview
        $previewRes = $this->getJson("/api/v1/billing/subscriptions/{$proSub->uuid}/refund-preview")->assertOk();
        $this->assertTrue($previewRes->json('data.eligible'));
        $this->assertSame('prorated', $previewRes->json('data.policy'));
        $estimated = (float) $previewRes->json('data.estimated_refund_amount');
        $this->assertGreaterThan(400.0, $estimated);
        $this->assertLessThan(500.0, $estimated);

        // 3. Cancel with request_refund=true -> auto-creates Refund Pending request
        $cancelRes = $this->postJson("/api/v1/billing/subscriptions/{$proSub->uuid}/cancel", [
            'reason' => 'too_expensive',
            'feedback' => 'Cancelling after 3 months.',
            'confirm' => true,
            'request_refund' => true,
        ])->assertOk();

        $refundUuid = $cancelRes->json('data.refund_request.uuid');
        $this->assertNotNull($refundUuid);
        $this->assertSame('pending', $cancelRes->json('data.refund_request.status'));

        // 4. Billing Summary: Total Paid = $790 ($190 + $600), Refund Pending = estimated, Net Paid stays $790 until confirmed!
        $summaryRes = $this->getJson('/api/v1/billing/summary')->assertOk();
        $this->assertEquals(790.0, (float) $summaryRes->json('data.primary.total_paid'));
        $this->assertEquals(0.0, (float) $summaryRes->json('data.primary.total_refunded'));
        $this->assertEquals($estimated, (float) $summaryRes->json('data.primary.refund_pending'));
        $this->assertEquals(790.0, (float) $summaryRes->json('data.primary.net_paid'));

        // 5. Complete Billing History includes BOTH historical payments (Starter + Professional)
        $historyRes = $this->getJson('/api/v1/billing/history')->assertOk();
        $this->assertCount(2, $historyRes->json('data'));
        $this->assertSame('pending', $historyRes->json('data.0.refund_status'));

        // 6. Customer refund list hides internal admin_notes
        $refundsRes = $this->getJson('/api/v1/billing/refunds')->assertOk();
        $this->assertCount(1, $refundsRes->json('data'));
        $this->assertArrayNotHasKey('admin_notes', $refundsRes->json('data.0'));

        // 7. Withdraw pending refund request
        $this->postJson("/api/v1/billing/refunds/{$refundUuid}/withdraw")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        // Summary refund_pending drops back to 0
        $this->getJson('/api/v1/billing/summary')
            ->assertOk()
            ->assertJsonPath('data.primary.refund_pending', 0);
    }
}

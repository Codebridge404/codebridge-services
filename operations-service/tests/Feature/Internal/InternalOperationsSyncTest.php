<?php

namespace Tests\Feature\Internal;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class InternalOperationsSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $token = 'test_internal_ops_token_2026';

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('services.auth.internal_token', $this->token);
    }

    public function test_internal_endpoints_require_valid_internal_service_token(): void
    {
        $this->getJson('/api/v1/internal/search?q=REC')->assertStatus(401);
        $this->getJson('/api/v1/internal/deliveries')->assertStatus(401);
        $this->postJson('/api/v1/internal/deliveries/1/replay')->assertStatus(401);

        $this->withHeaders(['X-Internal-Service-Token' => 'wrong-token'])
            ->getJson('/api/v1/internal/search?q=REC')
            ->assertStatus(401);
    }

    public function test_internal_search_returns_matching_sales_receipts(): void
    {
        DB::table('sales')->insert([
            'tenant_id' => 10,
            'outlet_id' => 1,
            'register_id' => 1,
            'user_id' => 1,
            'receipt_number' => 'REC-BURGER-001',
            'idempotency_key' => (string) Str::uuid(),
            'subtotal' => 25.00,
            'grand_total' => 25.00,
            'currency' => 'USD',
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeaders(['X-Internal-Service-Token' => $this->token])
            ->getJson('/api/v1/internal/search?q=BURGER&limit=5')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'data.pos_invoices')
            ->assertJsonPath('data.pos_invoices.0.invoice_number', 'REC-BURGER-001');
    }

    public function test_internal_deliveries_and_idempotent_replay(): void
    {
        $providerId = DB::table('tenant_payment_provider_accounts')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => 10,
            'name' => 'Bakong KHQR',
            'provider' => 'bakong_khqr',
            'merchant_id' => 'M-OPS-1',
            'environment' => 'sandbox',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $processedId = DB::table('payment_webhook_events')->insertGetId([
            'tenant_id' => 10,
            'provider_account_id' => $providerId,
            'dedup_key' => 'khqr_evt_done_1',
            'event_type' => 'khqr.paid',
            'status' => 'completed',
            'attempts' => 1,
            'verified_payload' => json_encode(['tran_id' => 'TXN-1', 'signature' => 'secret_sig_should_hide']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $failedId = DB::table('payment_webhook_events')->insertGetId([
            'tenant_id' => 10,
            'provider_account_id' => $providerId,
            'dedup_key' => 'khqr_evt_fail_2',
            'event_type' => 'khqr.paid',
            'status' => 'failed',
            'attempts' => 1,
            'verified_payload' => json_encode(['tran_id' => 'TXN-2']),
            'last_error' => 'Temporary timeout',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $missingPayloadId = DB::table('payment_webhook_events')->insertGetId([
            'tenant_id' => 10,
            'provider_account_id' => $providerId,
            'dedup_key' => 'khqr_evt_nopayload_3',
            'event_type' => 'khqr.paid',
            'status' => 'failed',
            'attempts' => 1,
            'verified_payload' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $listRes = $this->withHeaders(['X-Internal-Service-Token' => $this->token])
            ->getJson('/api/v1/internal/deliveries?provider=bakong_khqr')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $this->assertStringNotContainsString('secret_sig_should_hide', $listRes->getContent());

        // Already-processed event cannot settle twice
        $this->withHeaders(['X-Internal-Service-Token' => $this->token])
            ->postJson("/api/v1/internal/deliveries/{$processedId}/replay")
            ->assertOk()
            ->assertJsonPath('data.status', 'duplicate')
            ->assertJsonPath('data.applied', false);

        // A stored payload without a linked, verified payment cannot settle.
        $this->withHeaders(['X-Internal-Service-Token' => $this->token])
            ->postJson("/api/v1/internal/deliveries/{$failedId}/replay")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'REPLAY_REQUIRES_MANUAL_INVESTIGATION');

        // Missing payload requires manual investigation
        $this->withHeaders(['X-Internal-Service-Token' => $this->token])
            ->postJson("/api/v1/internal/deliveries/{$missingPayloadId}/replay")
            ->assertStatus(422)
            ->assertJsonPath('code', 'REPLAY_REQUIRES_MANUAL_INVESTIGATION');
    }

    public function test_replay_verifies_the_bound_qr_and_settles_the_payment_once(): void
    {
        Config::set('services.bakong.token', 'sandbox-token');
        $saleId = DB::table('sales')->insertGetId([
            'tenant_id' => 10, 'outlet_id' => 1, 'register_id' => 1, 'user_id' => 1,
            'receipt_number' => 'REC-REPLAY-ONE', 'idempotency_key' => (string) Str::uuid(),
            'subtotal' => 25.00, 'grand_total' => 25.00, 'currency' => 'USD', 'status' => 'pending',
        ]);
        $paymentId = DB::table('payments')->insertGetId([
            'tenant_id' => 10, 'sale_id' => $saleId, 'tender_type' => 'khqr', 'amount' => 25.00,
            'currency' => 'USD', 'status' => 'pending',
        ]);
        $qr = md5('local-test-qr');
        $attemptId = DB::table('payment_attempts')->insertGetId([
            'tenant_id' => 10, 'payment_id' => $paymentId, 'merchant_reference' => 'REC-REPLAY-ONE',
            'provider_transaction_id' => $qr, 'amount' => 25, 'currency' => 'USD', 'status' => 'pending',
        ]);
        $eventId = DB::table('payment_webhook_events')->insertGetId([
            'tenant_id' => 10, 'payment_attempt_id' => $attemptId, 'dedup_key' => 'replay-one',
            'event_type' => 'bakong_khqr_webhook', 'status' => 'failed',
        ]);
        Http::fake(['*/check_transaction_by_md5' => Http::response([
            'responseCode' => 0, 'data' => ['amount' => 25, 'currency' => 'USD'],
        ])]);

        $this->withHeader('X-Internal-Service-Token', $this->token)
            ->postJson("/api/v1/internal/deliveries/{$eventId}/replay")
            ->assertOk()->assertJsonPath('data.applied', true);
        $this->postJson("/api/v1/internal/deliveries/{$eventId}/replay")
            ->assertOk()->assertJsonPath('data.status', 'duplicate');
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'status' => 'paid']);
        $this->assertDatabaseHas('sales', ['id' => $saleId, 'status' => 'completed']);
        Http::assertSentCount(1);
    }
}

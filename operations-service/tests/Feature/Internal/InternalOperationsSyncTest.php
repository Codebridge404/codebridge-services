<?php

namespace Tests\Feature\Internal;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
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
            'status' => 'processed',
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

        // Failed event with verified payload replays cleanly
        $this->withHeaders(['X-Internal-Service-Token' => $this->token])
            ->postJson("/api/v1/internal/deliveries/{$failedId}/replay")
            ->assertOk()
            ->assertJsonPath('data.status', 'replayed')
            ->assertJsonPath('data.applied', true);

        // Missing payload requires manual investigation
        $this->withHeaders(['X-Internal-Service-Token' => $this->token])
            ->postJson("/api/v1/internal/deliveries/{$missingPayloadId}/replay")
            ->assertStatus(422)
            ->assertJsonPath('code', 'REPLAY_REQUIRES_MANUAL_INVESTIGATION');
    }
}

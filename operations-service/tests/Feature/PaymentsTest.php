<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test public webhook callback endpoint.
     */
    public function test_payment_webhook_callback(): void
    {
        config(['services.payments.aba_webhook_secret' => '']);
        $payload = ['tran_id' => 'TXN-998877', 'status' => 'APPROVED'];
        $this->postJson('/api/v1/payment-callbacks/aba', $payload)->assertServiceUnavailable();
        config(['services.payments.aba_webhook_secret' => 'aba-test-signature-key']);
        $this->postJson('/api/v1/payment-callbacks/aba', $payload)->assertUnauthorized();
        $signature = hash_hmac('sha256', json_encode($payload), 'aba-test-signature-key');
        $this->withHeader('X-ABA-Signature', $signature)->postJson('/api/v1/payment-callbacks/aba', $payload)
            ->assertServiceUnavailable()->assertJsonPath('code', 'ABA_SETTLEMENT_UNAVAILABLE');
    }

    /**
     * Test reconciliation endpoints require authentication.
     */
    public function test_reconciliation_requires_authentication(): void
    {
        $this->getJson('/api/v1/reconciliation/exceptions')->assertStatus(401);
    }

    /**
     * Test authenticated accountant can view reconciliation exceptions.
     */
    public function test_accountant_can_view_reconciliation(): void
    {
        $accountant = User::factory()->create([
            'role' => 'accountant',
        ]);

        Sanctum::actingAs($accountant, ['*']);

        $this->getJson('/api/v1/reconciliation/exceptions')->assertStatus(200);
    }
}

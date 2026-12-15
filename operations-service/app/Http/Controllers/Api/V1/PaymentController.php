<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\GenerateKhqrRequest;
use App\Services\BakongService;
use App\Services\PosBffService;
use Illuminate\Http\JsonResponse;
use App\Traits\ResolvesTenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * [BD-0013] Dynamic NBC Bakong KHQR, Cash Tender & Payment State Machine Controller.
 *
 * @ticket BD-0013
 * @component operations-service
 * @file codebridge-services/operations-service/app/Http/Controllers/Api/V1/PaymentController.php
 * @related-service App\Services\BakongService
 * @entry-point POST /api/v1/payments/khqr, POST /api/v1/payments/callback
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * 1. Generates dynamic Bakong KHQR payloads for secondary customer screens.
 * 2. Manages 8-state payment lifecycle (created, pending, paid, refunded).
 * 3. Server-to-server webhook verification and transaction status validation.
 */
class PaymentController extends Controller
{
    use ResolvesTenantContext;

    protected BakongService $bakongService;

    public function __construct(BakongService $bakongService)
    {
        $this->bakongService = $bakongService;
    }

    /**
     * Generate KHQR for Dynamic Cashier Display or Customer-facing Tablet
     */
    public function generateKhqr(GenerateKhqrRequest $request, PosBffService $pos)
    {
        $this->getTenantId($request, true);
        $validated = $request->validated();

        return DB::transaction(function () use ($request, $validated, $pos) {
            $sale = DB::table('sales')->where('id', $validated['sale_id'])->lockForUpdate()->first();
            abort_unless($sale, 404, 'Referenced sale record not found.');
            $this->authorizeTenantResource($sale->tenant_id, $request, 'Sale');
            abort_unless($sale->tenant_id && $sale->grand_total > 0
                && ! in_array($sale->status, ['voided', 'refunded', 'cancelled'], true)
                && $sale->split_status !== 'split_parent', 422, 'This sale cannot be paid by KHQR.');
            abort_if(DB::table('payments')->where('sale_id', $sale->id)->where('status', 'paid')->exists(), 422, 'This sale already has a settled payment.');

            $data = $pos->attachOrReuseKhqrAttempt($sale, (string) $sale->tenant_id, [
                'khqr_currency' => $sale->currency,
            ]);

            return response()->json(['status' => 'success', 'data' => $data], 201);
        }, 3);
    }

    /**
     * Check payment status against database and NBC Bakong Open API
     */
    public function checkStatus(Request $request, $id)
    {
        $this->getTenantId($request, true);

        $attempt = DB::table('payment_attempts')->where('id', $id)->first()
            ?? DB::table('payment_attempts')->where('merchant_reference', $id)->first()
            ?? DB::table('payment_attempts')->where('payment_id', $id)->first();

        if (!$attempt) {
            return response()->json([
                'status' => 'error',
                'message' => 'Payment attempt record not found.',
            ], 404);
        }

        $this->authorizeTenantResource($attempt->tenant_id, $request, 'PaymentAttempt');

        if ($attempt->status === 'paid') {
            return response()->json([
                'status' => 'success',
                'paid' => true,
                'attempt' => $attempt,
            ]);
        }

        [$attempt, $bakongRes] = $this->checkBoundAttempt($attempt);

        return response()->json([
            'status' => 'success',
            'paid' => $attempt->status === 'paid',
            'bakong_verification' => $bakongRes,
            'attempt' => $attempt,
        ]);
    }

    /**
     * Verify or confirm payment using customer receipt transaction hash
     */
    public function confirmHash(Request $request, $id)
    {
        $this->getTenantId($request, true);

        $attempt = DB::table('payment_attempts')->where('id', $id)->first()
            ?? DB::table('payment_attempts')->where('merchant_reference', $id)->first()
            ?? DB::table('payment_attempts')->where('payment_id', $id)->first();

        if (!$attempt) {
            return response()->json([
                'status' => 'error',
                'message' => 'Payment attempt not found.',
            ], 404);
        }

        $this->authorizeTenantResource($attempt->tenant_id, $request, 'PaymentAttempt');

        $hash = trim((string) ($request->input('hash') ?? $request->input('transaction_hash')));
        if (empty($hash)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Transaction hash is required.',
            ], 422);
        }

        [$attempt, $bakongRes] = $this->checkBoundAttempt($attempt);
        $isPaid = $attempt->status === 'paid';

        return response()->json([
            'status' => $isPaid ? 'success' : 'error',
            'paid' => $isPaid,
            'transaction_hash' => $hash,
            'bakong_verification' => $bakongRes,
            'attempt' => $attempt,
        ], $isPaid ? 200 : 422);
    }

    private function checkBoundAttempt(object $attempt): array
    {
        $response = ['paid' => $attempt->status === 'paid'];
        $md5 = $this->attemptQrHash($attempt);
        if ($attempt->status !== 'pending' || $md5 === null) {
            return [$attempt, $response];
        }

        $response = $this->bakongService->checkTransactionByMd5($md5);
        if (! $this->bakongResponseMatchesAttempt($response, $attempt)) {
            return [$attempt, $response];
        }

        return DB::transaction(function () use ($attempt, $response, $md5) {
            $locked = DB::table('payment_attempts')->where('id', $attempt->id)->lockForUpdate()->first();
            if ($locked && $locked->status === 'pending' && $this->attemptQrHash($locked) === $md5
                && (float) $locked->amount === (float) $attempt->amount && $locked->currency === $attempt->currency) {
                $updated = DB::table('payments')->where('id', $locked->payment_id)->where('tenant_id', $locked->tenant_id)
                    ->where('status', 'pending')->update(['status' => 'paid', 'updated_at' => now()]);
                if ($updated) {
                    DB::table('payment_attempts')->where('id', $locked->id)->update(['status' => 'paid', 'updated_at' => now()]);
                    $locked->status = 'paid';
                    $saleId = DB::table('payments')->where('id', $locked->payment_id)->value('sale_id');
                    DB::table('sales')->where('id', $saleId)->where('tenant_id', $locked->tenant_id)
                        ->whereIn('status', ['pending', 'bill_requested'])->update(['status' => 'completed', 'updated_at' => now()]);
                }
            }

            return [$locked ?? $attempt, $response];
        }, 3);
    }

    private function attemptQrHash(object $attempt): ?string
    {
        $qr = json_decode((string) $attempt->raw_payload, true);
        $md5 = $qr['md5'] ?? $attempt->provider_transaction_id;

        return is_string($md5) && preg_match('/^[a-f0-9]{32}$/iD', $md5) ? $md5 : null;
    }

    /**
     * Simulate Sandbox Payment Approval (strictly disabled outside local/testing opt-in)
     */
    public function simulatePay(Request $request, $id)
    {
        if (!app()->environment(['local', 'testing']) || !config('services.payments.allow_simulation', false)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Payment simulation is disabled in this environment.',
            ], 403);
        }

        $this->getTenantId($request, true);

        $attempt = DB::table('payment_attempts')->where('id', $id)->first()
            ?? DB::table('payment_attempts')->where('payment_id', $id)->first();

        if (!$attempt) {
            return response()->json([
                'status' => 'error',
                'message' => 'Payment attempt not found.',
            ], 404);
        }

        $this->authorizeTenantResource($attempt->tenant_id, $request, 'PaymentAttempt');

        DB::transaction(function () use ($attempt) {
            DB::table('payment_attempts')->where('id', $attempt->id)->update([
                'status' => 'paid',
                'updated_at' => now(),
            ]);

            DB::table('payments')->where('id', $attempt->payment_id)->update([
                'status' => 'paid',
                'updated_at' => now(),
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Payment simulated & approved successfully.',
            'paid' => true,
        ]);
    }

    /**
     * ABA PayWay callback receiver (verifies HMAC when configured and redacts logs)
     */
    public function abaCallback(Request $request): JsonResponse
    {
        $this->requireWebhookSignature($request, 'services.payments.aba_webhook_secret',
            ['X-ABA-Signature', 'X-PayWay-Signature', 'X-Webhook-Signature']);

        return response()->json([
            'status' => 'error',
            'code' => 'ABA_SETTLEMENT_UNAVAILABLE',
            'message' => 'ABA settlement is unavailable until provider verification is configured.',
        ], 503);
    }

    public function khqrWebhook(Request $request): JsonResponse
    {
        $this->requireWebhookSignature($request, 'services.bakong.webhook_secret', ['X-Bakong-Signature', 'X-Webhook-Signature']);
        $payload = $request->validate([
            'hash' => ['nullable', 'string', 'max:100'],
            'transaction_hash' => ['nullable', 'string', 'max:100'],
            'external_transaction_id' => ['nullable', 'string', 'max:100'],
            'merchant_reference' => ['nullable', 'string', 'max:100'],
            'bill_number' => ['nullable', 'string', 'max:100'],
            'reference' => ['nullable', 'string', 'max:100'],
            'data.hash' => ['nullable', 'string', 'max:100'],
            'data.merchantReference' => ['nullable', 'string', 'max:100'],
            'data.bill_number' => ['nullable', 'string', 'max:100'],
        ]);
        $hash = $payload['hash'] ?? $payload['transaction_hash'] ?? data_get($payload, 'data.hash') ?? $payload['external_transaction_id'] ?? null;
        $reference = $payload['merchant_reference'] ?? $payload['bill_number'] ?? $payload['reference']
            ?? data_get($payload, 'data.merchantReference') ?? data_get($payload, 'data.bill_number');
        $dedupKey = 'bakong_'.hash('sha256', ($hash ?? '').'|'.($reference ?? ''));
        $attempts = DB::table('payment_attempts')
            ->when($reference !== null, fn ($query) => $query->where('merchant_reference', $reference),
                fn ($query) => $query->where('provider_transaction_id', $hash ?: ''))
            ->limit(2)->get();
        if ($attempts->count() !== 1) {
            return response()->json([
                'status' => 'error', 'message' => 'No unique payment attempt matches this delivery.',
                'data' => ['settled' => false],
            ], 422);
        }

        $attempt = $attempts->first();
        $eventId = DB::transaction(function () use ($attempt, $dedupKey, $hash, $reference) {
            DB::table('payment_attempts')->where('id', $attempt->id)->lockForUpdate()->first();
            $existing = DB::table('payment_webhook_events')->where('payment_attempt_id', $attempt->id)
                ->where('dedup_key', $dedupKey)->value('id');

            return $existing ?? DB::table('payment_webhook_events')->insertGetId([
                'tenant_id' => $attempt->tenant_id,
                'payment_attempt_id' => $attempt->id,
                'dedup_key' => $dedupKey,
                'event_type' => 'bakong_khqr_webhook',
                'status' => 'received',
                'verified_payload' => json_encode(['hash' => $hash, 'merchant_reference' => $reference]),
                'received_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 3);
        $result = $this->verifyBakongDelivery((int) $eventId);

        return response()->json([
            'status' => 'success',
            'message' => $result['settled'] ? 'NBC Bakong KHQR transaction verified.' : 'NBC Bakong KHQR transaction pending verification.',
            'data' => array_merge($result, [
                'transaction_hash' => $hash,
                'merchant_reference' => $reference,
                'payment_id' => $attempt->payment_id,
            ]),
        ], $result['settled'] ? 200 : 202);
    }

    public function verifyBakongDelivery(int $eventId): array
    {
        $event = DB::table('payment_webhook_events')->where('id', $eventId)->first();
        if (! $event || $event->event_type !== 'bakong_khqr_webhook' || ! $event->payment_attempt_id) {
            return ['settled' => false, 'applied' => false];
        }
        $attempt = DB::table('payment_attempts')->where('id', $event->payment_attempt_id)
            ->where('tenant_id', $event->tenant_id)->first();
        if (! $attempt) {
            return ['settled' => false, 'applied' => false];
        }
        if ($event->status === 'completed' || ($event->status === 'processed' && $attempt->status === 'paid')) {
            return ['settled' => true, 'applied' => false];
        }

        // Verify the server-created QR against the provider, independent of the submitted transaction identifier.
        $md5 = $this->attemptQrHash($attempt);
        $verified = $md5 !== null && $this->bakongResponseMatchesAttempt($this->bakongService->checkTransactionByMd5($md5), $attempt);

        return DB::transaction(function () use ($event, $attempt, $verified, $md5) {
            $locked = DB::table('payment_attempts')->where('id', $attempt->id)->lockForUpdate()->first();
            $delivery = DB::table('payment_webhook_events')->where('id', $event->id)->lockForUpdate()->first();
            $payment = $locked ? DB::table('payments')->where('id', $locked->payment_id)
                ->where('tenant_id', $event->tenant_id)->lockForUpdate()->first() : null;
            if (! $delivery || ! $payment) {
                return ['settled' => false, 'applied' => false];
            }
            if ($locked->status === 'paid' && $payment->status === 'paid') {
                DB::table('payment_webhook_events')->where('id', $event->id)->update([
                    'status' => 'completed', 'processed_at' => now(), 'updated_at' => now(),
                ]);

                return ['settled' => true, 'applied' => false];
            }
            $applied = $verified && $this->attemptQrHash($locked) === $md5
                && (float) $locked->amount === (float) $attempt->amount && $locked->currency === $attempt->currency
                && $locked->status === 'pending' && $payment->status === 'pending';
            if ($applied) {
                DB::table('payment_attempts')->where('id', $locked->id)->update(['status' => 'paid', 'updated_at' => now()]);
                DB::table('payments')->where('id', $payment->id)->update(['status' => 'paid', 'updated_at' => now()]);
                DB::table('sales')->where('id', $payment->sale_id)->where('tenant_id', $event->tenant_id)
                    ->whereIn('status', ['pending', 'bill_requested'])->update(['status' => 'completed', 'updated_at' => now()]);
            }

            DB::table('payment_webhook_events')->where('id', $event->id)->update([
                'status' => $applied ? 'completed' : 'failed',
                'processed_at' => $applied ? now() : null,
                'attempts' => $delivery->attempts + 1,
                'last_error' => $applied ? null : 'Payment transaction not verified.',
                'updated_at' => now(),
            ]);

            return ['settled' => $applied, 'applied' => $applied];
        }, 3);
    }

    private function requireWebhookSignature(Request $request, string $configKey, array $headers): void
    {
        $secret = (string) config($configKey, '');
        abort_if(trim($secret) === '', 503, 'Payment callback verification is unavailable.');
        $signature = null;
        foreach ($headers as $header) {
            $signature ??= $request->header($header);
        }
        abort_unless(is_string($signature) && hash_equals(
            hash_hmac('sha256', $request->getContent(), $secret),
            strtolower(trim($signature)),
        ), 401, 'Invalid webhook signature.');
    }

    /**
     * Confirm Bakong API paid status and ensure returned amount & currency match DB attempt.
     */
    protected function bakongResponseMatchesAttempt(array $bakongRes, object $attempt): bool
    {
        if (empty($bakongRes['paid'])) {
            return false;
        }

        $data = is_array($bakongRes['data'] ?? null) ? $bakongRes['data'] : [];
        if (! isset($data['amount'], $data['currency']) || ! is_numeric($data['amount'])
            || ! is_string($data['currency']) || $data['currency'] === '') {
            return false;
        }

        if (is_numeric($data['amount'])) {
            if (abs((float) $data['amount'] - (float) $attempt->amount) >= 0.01) {
                Log::warning('Bakong verification amount mismatch rejected.', [
                    'attempt_id' => $attempt->id,
                    'expected' => (float) $attempt->amount,
                    'received' => (float) $data['amount'],
                ]);
                return false;
            }
        }

        if (!empty($data['currency']) && is_string($data['currency'])) {
            $expectedCurrency = strtoupper((string) ($attempt->currency ?? 'USD'));
            if (strtoupper($data['currency']) !== $expectedCurrency) {
                Log::warning('Bakong verification currency mismatch rejected.', [
                    'attempt_id' => $attempt->id,
                    'expected' => $expectedCurrency,
                    'received' => strtoupper($data['currency']),
                ]);
                return false;
            }
        }

        return true;
    }
}

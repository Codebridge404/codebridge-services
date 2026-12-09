<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Support\SchemaGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Internal read/replay endpoints for auth-service Super Admin Omni-Search and Delivery Log aggregation.
 * Protected by InternalServiceAuthMiddleware (X-Internal-Service-Token).
 */
class InternalOperationsSyncController extends Controller
{
    /**
     * Search POS sales / receipts for Super Admin Omni-Search.
     * GET /api/v1/internal/search?q=...&limit=5
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $query = trim((string) $validated['q']);
        $limit = (int) ($validated['limit'] ?? 5);
        $like = '%'.SchemaGuard::escapeLike($query).'%';

        if (! SchemaGuard::hasTable('sales')) {
            return response()->json([
                'status' => 'success',
                'data' => ['pos_invoices' => []],
            ]);
        }

        $hasInternalRef = SchemaGuard::hasColumn('sales', 'internal_reference');

        $rows = DB::table('sales')
            ->where(function ($q) use ($like, $hasInternalRef) {
                $q->where('receipt_number', 'like', $like)
                    ->orWhere('offline_id', 'like', $like)
                    ->orWhere('customer_name', 'like', $like);
                if ($hasInternalRef) {
                    $q->orWhere('internal_reference', 'like', $like);
                }
            })
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'tenant_id', 'receipt_number', 'grand_total', 'currency', 'status', 'created_at'])
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'numeric_id' => (int) $row->id,
                'invoice_number' => (string) ($row->receipt_number ?? ''),
                'amount' => (float) ($row->grand_total ?? 0),
                'currency' => (string) ($row->currency ?? 'USD'),
                'status' => (string) ($row->status ?? 'completed'),
                'tenant_id' => $row->tenant_id !== null ? (int) $row->tenant_id : null,
                'source' => 'operations-service',
            ])
            ->values()
            ->all();

        return response()->json([
            'status' => 'success',
            'data' => [
                'pos_invoices' => $rows,
            ],
        ]);
    }

    /**
     * List POS payment webhook events (ABA PayWay / Bakong KHQR) for Super Admin Delivery Logs.
     * GET /api/v1/internal/deliveries
     */
    public function deliveries(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'provider' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'string', 'max:30'],
            'event_type' => ['nullable', 'string', 'max:100'],
            'tenant_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if (! SchemaGuard::hasTable('payment_webhook_events')) {
            return response()->json([
                'status' => 'success',
                'data' => [],
                'meta' => ['total' => 0],
            ]);
        }

        $query = DB::table('payment_webhook_events as pwe')
            ->leftJoin('tenant_payment_provider_accounts as ppa', 'ppa.id', '=', 'pwe.provider_account_id')
            ->orderByDesc('pwe.id')
            ->select([
                'pwe.id',
                'pwe.tenant_id',
                'pwe.dedup_key',
                'pwe.event_type',
                'pwe.status',
                'pwe.attempts',
                'pwe.verified_payload',
                'pwe.last_error',
                'pwe.received_at',
                'pwe.processed_at',
                'pwe.created_at',
                'ppa.provider as provider_name',
                'ppa.merchant_id as merchant_id',
            ]);

        if (! empty($validated['provider'])) {
            $query->where('ppa.provider', $validated['provider']);
        }
        if (! empty($validated['status'])) {
            $query->where('pwe.status', $validated['status']);
        }
        if (! empty($validated['event_type'])) {
            $query->where('pwe.event_type', $validated['event_type']);
        }
        if (! empty($validated['tenant_id'])) {
            $query->where('pwe.tenant_id', (int) $validated['tenant_id']);
        }
        if (! empty($validated['from'])) {
            $query->where('pwe.created_at', '>=', $validated['from']);
        }
        if (! empty($validated['to'])) {
            $query->where('pwe.created_at', '<=', $validated['to']);
        }

        $perPage = (int) ($validated['per_page'] ?? 25);
        $rows = $query->limit($perPage)->get()->map(function ($row) {
            $payload = is_string($row->verified_payload)
                ? (json_decode($row->verified_payload, true) ?: [])
                : (is_array($row->verified_payload) ? $row->verified_payload : []);

            $sanitizedPayload = collect($payload)
                ->except(['signature', 'hash', 'api_key', 'secret', 'token', 'access_token'])
                ->all();

            return [
                'id' => 'ops-'.$row->id,
                'numeric_id' => (int) $row->id,
                'source_service' => 'operations-service',
                'tenant_id' => $row->tenant_id !== null ? (int) $row->tenant_id : null,
                'direction' => 'inbound',
                'provider' => (string) ($row->provider_name ?? 'bakong_khqr'),
                'event_type' => (string) $row->event_type,
                'status' => (string) $row->status,
                'attempts' => (int) $row->attempts,
                'destination_masked' => $row->merchant_id ? 'merchant:'.$row->merchant_id : null,
                'sanitized_payload' => $sanitizedPayload,
                'last_error' => $row->last_error,
                'idempotency_key' => (string) $row->dedup_key,
                'created_at' => $row->created_at,
                'processed_at' => $row->processed_at,
            ];
        })->values()->all();

        return response()->json([
            'status' => 'success',
            'data' => $rows,
            'meta' => ['total' => count($rows)],
        ]);
    }

    /**
     * Safely replay an operations-service payment webhook event with idempotency protection.
     * POST /api/v1/internal/deliveries/{id}/replay
     */
    public function replayDelivery(int $id): JsonResponse
    {
        if (! SchemaGuard::hasTable('payment_webhook_events')) {
            return response()->json(['status' => 'error', 'message' => 'Webhook table unavailable.'], 404);
        }

        $result = DB::transaction(function () use ($id) {
            $event = DB::table('payment_webhook_events')->where('id', $id)->lockForUpdate()->first();
            if (! $event) {
                return ['http' => 404, 'body' => ['status' => 'error', 'message' => 'Operations delivery event not found.']];
            }

            if ($event->status === 'processed') {
                DB::table('payment_webhook_events')->where('id', $id)->update([
                    'attempts' => ((int) $event->attempts) + 1,
                    'updated_at' => now(),
                ]);

                return [
                    'http' => 200,
                    'body' => [
                        'status' => 'success',
                        'data' => [
                            'id' => 'ops-'.$id,
                            'status' => 'duplicate',
                            'applied' => false,
                            'message' => 'Payment webhook already processed; skipped duplicate settlement.',
                        ],
                    ],
                ];
            }

            if (empty($event->verified_payload)) {
                return [
                    'http' => 422,
                    'body' => [
                        'status' => 'error',
                        'code' => 'REPLAY_REQUIRES_MANUAL_INVESTIGATION',
                        'message' => 'Missing verified payload; manual investigation required.',
                    ],
                ];
            }

            DB::table('payment_webhook_events')->where('id', $id)->update([
                'attempts' => ((int) $event->attempts) + 1,
                'status' => 'processed',
                'processed_at' => now(),
                'last_error' => null,
                'updated_at' => now(),
            ]);

            return [
                'http' => 200,
                'body' => [
                    'status' => 'success',
                    'data' => [
                        'id' => 'ops-'.$id,
                        'status' => 'replayed',
                        'applied' => true,
                    ],
                ],
            ];
        });

        return response()->json($result['body'], $result['http']);
    }
}

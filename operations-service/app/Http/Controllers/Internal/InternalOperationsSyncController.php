<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Controller;
use App\Support\LogRedactor;
use App\Support\SchemaGuard;
use Carbon\Carbon;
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
    public function deliveries(Request $request, ?int $id = null): JsonResponse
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

        if ($id !== null) {
            $query->where('pwe.id', $id);
        }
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

            $sanitizedPayload = LogRedactor::sanitizeArray(collect($payload)
                ->except(['signature', 'hash', 'api_key', 'secret', 'token', 'access_token'])->all());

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
                'destination_masked' => $row->merchant_id ? 'merchant:***'.substr($row->merchant_id, -4) : null,
                'sanitized_payload' => $sanitizedPayload,
                'last_error' => $row->last_error,
                'idempotency_key' => (string) $row->dedup_key,
                'created_at' => $row->created_at,
                'processed_at' => $row->processed_at,
            ];
        })->values()->all();

        if ($id !== null) {
            $row = $rows[0] ?? null;

            return response()->json(['status' => $row ? 'success' : 'error', 'data' => $row], $row ? 200 : 404);
        }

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
    public function replayDelivery(int $id, PaymentController $payments): JsonResponse
    {
        $event = DB::table('payment_webhook_events')->where('id', $id)->first();
        if (! $event) {
            return response()->json(['status' => 'error', 'message' => 'Operations delivery event not found.'], 404);
        }
        if ($event->status === 'completed') {
            return response()->json([
                'status' => 'success',
                'data' => ['id' => 'ops-'.$id, 'status' => 'duplicate', 'applied' => false],
            ]);
        }

        $result = $payments->verifyBakongDelivery($id);
        if (! $result['settled']) {
            return response()->json([
                'status' => 'error',
                'code' => 'REPLAY_REQUIRES_MANUAL_INVESTIGATION',
                'message' => 'The provider could not verify a payment for this delivery.',
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'data' => ['id' => 'ops-'.$id, 'status' => $result['applied'] ? 'replayed' : 'duplicate', 'applied' => $result['applied']],
        ]);
    }

    /**
     * List normalized operations-service audit logs (catalog, inventory, finance, general operations)
     * for unified Super Admin & Tenant Security Governance inspection.
     * GET /api/v1/internal/audit-logs
     */
    public function auditLogs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['nullable', 'integer', 'min:1'],
            'module' => ['nullable', 'string', 'max:64'],
            'action' => ['nullable', 'string', 'max:100'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $tenantFilter = isset($validated['tenant_id']) ? (int) $validated['tenant_id'] : null;
        $moduleFilter = isset($validated['module']) && $validated['module'] !== 'all'
            ? strtolower(trim((string) $validated['module']))
            : null;
        $actionFilter = isset($validated['action']) ? trim((string) $validated['action']) : null;
        $fromDate = isset($validated['from_date']) ? Carbon::parse($validated['from_date'])->startOfDay() : null;
        $toDate = isset($validated['to_date']) ? Carbon::parse($validated['to_date'])->endOfDay() : null;
        $search = isset($validated['search']) ? strtolower(trim((string) $validated['search'])) : null;
        $limit = (int) ($validated['limit'] ?? 50);
        $fetchLimit = min($limit * 3, 300);

        $items = [];

        // 1. General operations audit_logs (Catalog, Products, Categories, POS, etc.)
        if (SchemaGuard::hasTable('audit_logs')) {
            $q = DB::table('audit_logs')->orderByDesc('created_at')->orderByDesc('id');
            if ($actionFilter) {
                $q->where('action', $actionFilter);
            }
            if ($fromDate) {
                $q->where('created_at', '>=', $fromDate);
            }
            if ($toDate) {
                $q->where('created_at', '<=', $toDate);
            }

            foreach ($q->limit($fetchLimit)->get() as $row) {
                $newValues = is_string($row->new_values)
                    ? (json_decode($row->new_values, true) ?: [])
                    : (is_array($row->new_values) ? $row->new_values : []);
                $oldValues = is_string($row->old_values)
                    ? (json_decode($row->old_values, true) ?: null)
                    : (is_array($row->old_values) ? $row->old_values : null);

                $rowTenantId = isset($newValues['tenant_id']) && is_numeric($newValues['tenant_id'])
                    ? (int) $newValues['tenant_id']
                    : null;
                $rowModule = strtolower((string) ($newValues['module'] ?? 'operations'));
                $rowUserName = (string) ($newValues['user_name'] ?? 'Operations User');

                $payload = LogRedactor::sanitizeArray(array_filter([
                    'auditable_type' => $row->auditable_type,
                    'auditable_id' => $row->auditable_id,
                    'outlet_id' => $row->outlet_id,
                    'old_values' => $oldValues,
                    'new_values' => $newValues,
                    'source' => 'operations-service',
                ], static fn ($v) => $v !== null));

                $items[] = [
                    'id' => 'ops-'.$row->id,
                    'user_id' => $row->user_id !== null ? (int) $row->user_id : null,
                    'user_name' => $rowUserName,
                    'tenant_id' => $rowTenantId,
                    'action' => (string) $row->action,
                    'module' => $rowModule,
                    'ip_address' => (string) ($row->ip_address ?: '127.0.0.1'),
                    'payload' => $payload,
                    'created_at' => (string) $row->created_at,
                    'source' => 'operations-service',
                ];
            }
        }

        // 2. Inventory governance audit logs
        if (($moduleFilter === null || $moduleFilter === 'inventory') && SchemaGuard::hasTable('inventory_master_audit_logs')) {
            $q = DB::table('inventory_master_audit_logs')->orderByDesc('created_at')->orderByDesc('id');
            if ($tenantFilter !== null) {
                $q->where('tenant_id', $tenantFilter);
            }
            if ($actionFilter) {
                $q->where('action', $actionFilter);
            }
            if ($fromDate) {
                $q->where('created_at', '>=', $fromDate);
            }
            if ($toDate) {
                $q->where('created_at', '<=', $toDate);
            }

            foreach ($q->limit($limit)->get() as $row) {
                $changes = is_string($row->changes)
                    ? (json_decode($row->changes, true) ?: [])
                    : (is_array($row->changes) ? $row->changes : []);

                $items[] = [
                    'id' => 'ops-inv-'.$row->id,
                    'user_id' => $row->user_id !== null ? (int) $row->user_id : null,
                    'user_name' => (string) ($row->user_name ?: 'Inventory Operator'),
                    'tenant_id' => $row->tenant_id !== null ? (int) $row->tenant_id : null,
                    'action' => (string) $row->action,
                    'module' => 'inventory',
                    'ip_address' => (string) ($row->ip_address ?: '127.0.0.1'),
                    'payload' => LogRedactor::sanitizeArray([
                        'entity_type' => $row->entity_type,
                        'entity_id' => $row->entity_id,
                        'changes' => $changes,
                        'source' => 'operations-service',
                    ]),
                    'created_at' => (string) $row->created_at,
                    'source' => 'operations-service',
                ];
            }
        }

        // 3. Finance audit logs
        if (($moduleFilter === null || $moduleFilter === 'finance') && SchemaGuard::hasTable('finance_audit_logs')) {
            $q = DB::table('finance_audit_logs')->orderByDesc('created_at')->orderByDesc('id');
            if ($tenantFilter !== null) {
                $q->where('tenant_id', $tenantFilter);
            }
            if ($actionFilter) {
                $q->where('action', $actionFilter);
            }
            if ($fromDate) {
                $q->where('created_at', '>=', $fromDate);
            }
            if ($toDate) {
                $q->where('created_at', '<=', $toDate);
            }

            foreach ($q->limit($limit)->get() as $row) {
                $payloadData = is_string($row->payload)
                    ? (json_decode($row->payload, true) ?: [])
                    : (is_array($row->payload) ? $row->payload : []);

                $items[] = [
                    'id' => 'ops-fin-'.$row->id,
                    'user_id' => $row->user_id !== null ? (int) $row->user_id : null,
                    'user_name' => (string) ($row->user_name ?: 'Finance Operator'),
                    'tenant_id' => $row->tenant_id !== null ? (int) $row->tenant_id : null,
                    'action' => (string) $row->action,
                    'module' => 'finance',
                    'ip_address' => '127.0.0.1',
                    'payload' => LogRedactor::sanitizeArray([
                        'entity_type' => $row->entity_type,
                        'entity_id' => $row->entity_id,
                        'details' => $payloadData,
                        'source' => 'operations-service',
                    ]),
                    'created_at' => (string) $row->created_at,
                    'source' => 'operations-service',
                ];
            }
        }

        // Apply uniform in-memory filtering (covers JSON-extracted tenant_id/module and free-text search)
        $filtered = array_values(array_filter($items, static function (array $item) use ($tenantFilter, $moduleFilter, $actionFilter, $search): bool {
            if ($tenantFilter !== null && $item['tenant_id'] !== $tenantFilter) {
                return false;
            }
            if ($moduleFilter !== null && strtolower((string) $item['module']) !== $moduleFilter) {
                return false;
            }
            if ($actionFilter !== null && $item['action'] !== $actionFilter) {
                return false;
            }
            if ($search !== null && $search !== '') {
                $haystack = strtolower(
                    ($item['action'] ?? '').' '.
                    ($item['module'] ?? '').' '.
                    ($item['user_name'] ?? '').' '.
                    ($item['ip_address'] ?? '')
                );
                if (! str_contains($haystack, $search)) {
                    return false;
                }
            }

            return true;
        }));

        usort($filtered, static function (array $a, array $b): int {
            $timeCmp = strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
            if ($timeCmp !== 0) {
                return $timeCmp;
            }

            return strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
        });

        $sliced = array_slice($filtered, 0, $limit);

        return response()->json([
            'status' => 'success',
            'data' => $sliced,
            'meta' => [
                'total' => count($filtered),
            ],
        ]);
    }
}

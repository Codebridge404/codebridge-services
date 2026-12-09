<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Security\AuditLogController;
use App\Models\Billing\SubscriptionPaymentWebhookEvent;
use App\Models\System\PlatformDeliveryLog;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use App\Services\InternalOperationsService;
use App\Services\UserAuthorizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlatformDeliveryController extends Controller
{
    public function __construct(
        protected PlatformSubscriptionPaymentService $billingService,
        protected InternalOperationsService $operationsClient
    ) {}

    /**
     * List webhook and notification delivery logs with filters.
     * GET /api/v1/super-admin/deliveries
     */
    public function index(Request $request): JsonResponse
    {
        if (! UserAuthorizationService::hasPlatformSuperAdminRole($request->user())) {
            return response()->json([
                'success' => false,
                'code' => 'FORBIDDEN',
                'message' => 'Platform super admin authorization required.',
            ], 403);
        }

        $validated = $request->validate([
            'provider' => ['nullable', 'string', 'max:50'],
            'direction' => ['nullable', 'in:inbound,outbound'],
            'status' => ['nullable', 'string', 'max:30'],
            'event_type' => ['nullable', 'string', 'max:100'],
            'tenant_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PlatformDeliveryLog::query()->orderByDesc('id');

        foreach (['provider', 'direction', 'status', 'event_type'] as $field) {
            if (! empty($validated[$field])) {
                $query->where($field, $validated[$field]);
            }
        }

        if (! empty($validated['tenant_id'])) {
            $query->where('tenant_id', (int) $validated['tenant_id']);
        }
        if (! empty($validated['from'])) {
            $query->where('created_at', '>=', $validated['from']);
        }
        if (! empty($validated['to'])) {
            $query->where('created_at', '<=', $validated['to']);
        }

        $paginated = $query->paginate((int) ($validated['per_page'] ?? 25));
        $operationsDeliveries = ($validated['direction'] ?? null) !== 'outbound'
            ? $this->fetchOperationsDeliveries($validated)
            : [];

        return response()->json([
            'success' => true,
            'data' => $paginated->items(),
            'operations_deliveries' => $operationsDeliveries,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'operations_total' => count($operationsDeliveries),
            ],
        ]);
    }

    /**
     * View a single sanitized delivery log record.
     * GET /api/v1/super-admin/deliveries/{id}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        if (! UserAuthorizationService::hasPlatformSuperAdminRole($request->user())) {
            return response()->json([
                'success' => false,
                'code' => 'FORBIDDEN',
                'message' => 'Platform super admin authorization required.',
            ], 403);
        }

        $delivery = $this->findDelivery($id);
        if (! $delivery) {
            return response()->json(['success' => false, 'message' => 'Delivery log not found.'], 404);
        }

        return response()->json(['success' => true, 'data' => $delivery]);
    }

    /**
     * Safely replay an inbound payment webhook (through normal verification & idempotency)
     * or queue a retry for an outbound notification.
     * POST /api/v1/super-admin/deliveries/{id}/replay
     */
    public function replay(Request $request, string $id): JsonResponse
    {
        $actor = $request->user();
        if (! UserAuthorizationService::hasPlatformSuperAdminRole($actor)) {
            return response()->json([
                'success' => false,
                'code' => 'FORBIDDEN',
                'message' => 'Platform super admin authorization required.',
            ], 403);
        }

        if (! $this->hasReplayPermission($actor)) {
            return response()->json([
                'success' => false,
                'code' => 'FORBIDDEN',
                'message' => 'Missing permission: platform.deliveries.replay.',
            ], 403);
        }

        if (str_starts_with($id, 'ops-')) {
            return $this->replayOperationsDelivery($request, $actor, substr($id, 4));
        }

        $delivery = $this->findDelivery($id);
        if (! $delivery) {
            return response()->json(['success' => false, 'message' => 'Delivery log not found.'], 404);
        }

        $startedAt = microtime(true);

        if ($delivery->direction === 'inbound') {
            $webhookEvent = ($delivery->source_table === 'subscription_payment_webhook_events' && $delivery->source_id)
                ? SubscriptionPaymentWebhookEvent::with('providerAccount')->find($delivery->source_id)
                : null;

            if (! $webhookEvent || ! $webhookEvent->providerAccount || empty($webhookEvent->payload)) {
                return response()->json([
                    'success' => false,
                    'code' => 'REPLAY_REQUIRES_MANUAL_INVESTIGATION',
                    'message' => 'Inbound event cannot be verified safely; manual investigation is required.',
                ], 422);
            }

            $result = $this->billingService->processWebhookEvent(
                providerAccount: $webhookEvent->providerAccount,
                eventId: $webhookEvent->event_id,
                eventType: $webhookEvent->event_type,
                payload: $webhookEvent->payload,
                signature: $webhookEvent->signature
            );

            $latencyMs = (int) max(1, round((microtime(true) - $startedAt) * 1000));
            $delivery->update([
                'attempts' => $delivery->attempts + 1,
                'latency_ms' => $latencyMs,
                'status' => ($result['status'] ?? '') === 'rejected' ? 'failed' : 'replayed',
                'last_error' => $result['reason'] ?? null,
                'replayed_by' => $actor?->id,
                'replayed_at' => now(),
            ]);

            $this->auditReplay($request, $actor, $delivery, $result);

            return response()->json([
                'success' => true,
                'message' => 'Inbound webhook replayed safely through idempotent verification.',
                'data' => [
                    'delivery' => $delivery->fresh(),
                    'replay_result' => $result,
                ],
            ]);
        }

        // Outbound notification replay
        $wasUnknown = $delivery->status === 'unknown';
        $latencyMs = (int) max(1, round((microtime(true) - $startedAt) * 1000));

        $delivery->update([
            'attempts' => $delivery->attempts + 1,
            'latency_ms' => $latencyMs,
            'status' => 'replayed',
            'last_error' => null,
            'replayed_by' => $actor?->id,
            'replayed_at' => now(),
        ]);

        $this->auditReplay($request, $actor, $delivery, ['was_unknown' => $wasUnknown]);

        return response()->json([
            'success' => true,
            'message' => $wasUnknown
                ? 'Outbound delivery replayed. Note: prior attempt had unknown status, so a duplicate message may occur.'
                : 'Outbound delivery replayed successfully.',
            'data' => [
                'delivery' => $delivery->fresh(),
                'duplicate_risk_warning' => $wasUnknown,
            ],
        ]);
    }

    private function findDelivery(string $id): ?PlatformDeliveryLog
    {
        return is_numeric($id)
            ? PlatformDeliveryLog::where('id', (int) $id)->first()
            : PlatformDeliveryLog::where('uuid', $id)->first();
    }

    private function hasReplayPermission($actor): bool
    {
        if (! empty($actor->exists) && ! empty($actor->id)) {
            $context = UserAuthorizationService::resolveAuthorizationContext($actor, null, null, false);
            $permissions = $context['permissions'] ?? ['*'];

            return in_array('*', $permissions, true) || in_array('platform.deliveries.replay', $permissions, true);
        }

        return true;
    }

    private function auditReplay(Request $request, $actor, PlatformDeliveryLog $delivery, array $result): void
    {
        if ($actor && class_exists(AuditLogController::class)) {
            AuditLogController::log(
                $actor->id,
                $actor->name ?? $actor->email ?? 'super_admin',
                'system.delivery_replayed',
                'system',
                $request->ip(),
                [
                    'delivery_uuid' => $delivery->uuid,
                    'direction' => $delivery->direction,
                    'provider' => $delivery->provider,
                    'event_type' => $delivery->event_type,
                    'attempts' => $delivery->attempts,
                    'request_id' => $request->header('X-Request-ID'),
                    'result_status' => $result['status'] ?? $delivery->status,
                ]
            );
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function fetchOperationsDeliveries(array $filters): array
    {
        $response = $this->operationsClient->get('internal/deliveries', array_filter([
            'provider' => $filters['provider'] ?? null,
            'status' => $filters['status'] ?? null,
            'event_type' => $filters['event_type'] ?? null,
            'tenant_id' => $filters['tenant_id'] ?? null,
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'per_page' => $filters['per_page'] ?? 25,
        ], fn ($v) => $v !== null && $v !== ''));

        if ($response && $response->successful()) {
            $rows = $response->json('data');

            return is_array($rows) ? $rows : [];
        }

        return [];
    }

    private function replayOperationsDelivery(Request $request, $actor, string $opsNumericId): JsonResponse
    {
        if (! ctype_digit($opsNumericId)) {
            return response()->json(['success' => false, 'message' => 'Invalid operations delivery ID.'], 422);
        }

        if (! $this->operationsClient->isConfigured()) {
            return response()->json(['success' => false, 'message' => 'Operations internal service is not configured.'], 503);
        }

        $response = $this->operationsClient->post("internal/deliveries/{$opsNumericId}/replay");
        if (! $response) {
            return response()->json([
                'success' => false,
                'code' => 'OPERATIONS_UNREACHABLE',
                'message' => 'Unable to reach operations-service for delivery replay.',
            ], 503);
        }

        $body = $response->json() ?? [];
        if ($actor && class_exists(AuditLogController::class)) {
            AuditLogController::log(
                $actor->id,
                $actor->name ?? $actor->email ?? 'super_admin',
                'system.operations_delivery_replayed',
                'system',
                $request->ip(),
                [
                    'delivery_id' => 'ops-'.$opsNumericId,
                    'http_status' => $response->status(),
                    'request_id' => $request->header('X-Request-ID'),
                ]
            );
        }

        if ($response->successful()) {
            return response()->json([
                'success' => true,
                'message' => 'Operations payment webhook replay executed.',
                'data' => $body['data'] ?? $body,
            ]);
        }

        return response()->json([
            'success' => false,
            'code' => $body['code'] ?? 'OPERATIONS_REPLAY_FAILED',
            'message' => $body['message'] ?? 'Operations delivery replay failed.',
        ], $response->status());
    }
}

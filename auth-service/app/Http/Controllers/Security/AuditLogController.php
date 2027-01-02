<?php

namespace App\Http\Controllers\Security;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuditLog\AuditLogResource;
use App\Models\Security\AuditLog;
use App\Services\InternalOperationsService;
use App\Services\UserAuthorizationService;
use App\Support\SchemaGuard;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * [BD-0061] Security & Audit Trail Log Inspection Engine
 *
 * @ticket BD-0061
 *
 * @component auth-service
 *
 * @file codebridge-services/auth-service/app/Http/Controllers/Api/V1/AuditLogController.php
 *
 * @related-model DB table audit_logs, App\Models\Auth\User
 *
 * @entry-point AuditLogController::index(), show(), export()
 *
 * @routes
 *  - GET  /api/v1/audit-logs
 *  - GET  /api/v1/audit-logs/{id}
 *  - GET  /api/v1/audit-logs/export
 *
 * @date-time 2026-10-23T15:40:00+07:00
 *
 * Process Capabilities:
 * Step 1 (Tenant Isolation): Restricts audit log visibility strictly to the requesting tenant partition.
 * Step 2 (Forensic Query Filtering): Filters immutable event logs by user_id, action type, IP address, and date window.
 * Step 3 (Request Payload Inspection): Decodes captured JSON changes (old values vs new values) for forensic tracking.
 * Step 4 (Pagination & Sorting): Returns chronological paginated audit trails with user and actor metadata.
 * Step 5 (Export & Compliance Delivery): Serializes historical audit records for regulatory compliance reviews.
 */
class AuditLogController extends Controller
{
    /**
     * Get system audit trail logs
     */
    public function index(Request $request)
    {
        $request->validate([
            'module' => ['nullable', 'string', 'max:64'],
            'action' => ['nullable', 'string', 'max:100'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:200'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $isPlatformSuperAdmin = UserAuthorizationService::hasPlatformSuperAdminRole($user);
        $tenantId = $user?->tenant_id ? (int) $user->tenant_id : null;

        if (! $isPlatformSuperAdmin && ! $tenantId) {
            return response()->json([
                'status' => 'error',
                'code' => 'TENANT_CONTEXT_REQUIRED',
                'message' => 'A valid tenant context is required to view audit logs.',
            ], 403);
        }

        $module = $request->query('module');

        $query = DB::table('audit_logs as a')
            ->leftJoin('users as u', 'a.user_id', '=', 'u.id');

        if (! $isPlatformSuperAdmin) {
            $query->where('a.tenant_id', $tenantId);
        } elseif ($request->filled('tenant_id')) {
            $query->where('a.tenant_id', $request->integer('tenant_id'));
        }

        if (! empty($module) && $module !== 'all') {
            $query->where('a.module', $module);
        }

        if ($request->filled('action')) {
            $query->where('a.action', $request->input('action'));
        }

        if ($request->filled('from_date')) {
            $query->where('a.created_at', '>=', Carbon::parse($request->input('from_date'))->startOfDay());
        }

        if ($request->filled('to_date')) {
            $query->where('a.created_at', '<=', Carbon::parse($request->input('to_date'))->endOfDay());
        }

        if ($request->filled('search')) {
            $search = SchemaGuard::containsLikePattern($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->whereRaw("LOWER(a.action) LIKE ? ESCAPE '!'", [$search])
                    ->orWhereRaw("LOWER(a.module) LIKE ? ESCAPE '!'", [$search])
                    ->orWhereRaw("LOWER(COALESCE(u.name, '')) LIKE ? ESCAPE '!'", [$search])
                    ->orWhereRaw("LOWER(COALESCE(a.ip_address, '')) LIKE ? ESCAPE '!'", [$search]);
            });
        }

        $perPage = min(max($request->integer('per_page', 100), 1), 100);
        $paginator = $query->select(
            'a.*',
            'u.name as user_name'
        )->orderBy('a.created_at', 'desc')
            ->orderBy('a.id', 'desc')
            ->paginate($perPage);

        $authItems = AuditLogResource::collection($paginator->items())->resolve($request);
        $opsItems = [];
        $opsTotal = 0;

        // Merge operations-service audit logs on page 1 (with graceful degradation if unavailable)
        if ($paginator->currentPage() === 1) {
            try {
                $opsClient = app(InternalOperationsService::class);
                $opsQuery = array_filter([
                    'tenant_id' => ! $isPlatformSuperAdmin
                        ? $tenantId
                        : ($request->filled('tenant_id') ? $request->integer('tenant_id') : null),
                    'module' => (! empty($module) && $module !== 'all') ? $module : null,
                    'action' => $request->filled('action') ? $request->input('action') : null,
                    'from_date' => $request->filled('from_date') ? $request->input('from_date') : null,
                    'to_date' => $request->filled('to_date') ? $request->input('to_date') : null,
                    'search' => $request->filled('search') ? $request->input('search') : null,
                    'limit' => $perPage,
                ], static fn ($v) => $v !== null && $v !== '');

                $opsResponse = $opsClient->get('internal/audit-logs', $opsQuery);
                if ($opsResponse && $opsResponse->successful()) {
                    $json = $opsResponse->json();
                    $rawOps = is_array($json['data'] ?? null) ? $json['data'] : [];
                    $opsTotal = (int) ($json['meta']['total'] ?? count($rawOps));
                    $opsItems = AuditLogResource::collection($rawOps)->resolve($request);
                }
            } catch (\Throwable) {
                // Keep auth-service audit logs available even when operations-service is unreachable
            }
        }

        $merged = array_merge($authItems, $opsItems);
        usort($merged, static function (array $a, array $b): int {
            $timeCmp = strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
            if ($timeCmp !== 0) {
                return $timeCmp;
            }

            return strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
        });

        $pageItems = array_slice($merged, 0, $perPage);
        $combinedTotal = $paginator->total() + $opsTotal;

        return response()->json([
            'status' => 'success',
            'data' => $pageItems,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => max(1, (int) ceil($combinedTotal / $perPage)),
                'per_page' => $paginator->perPage(),
                'total' => $combinedTotal,
            ],
            'message' => 'Audit logs retrieved successfully.',
        ]);
    }

    /**
     * Static Helper method to record audit events across services
     */
    public static function log($userId, string $userName, string $action, string $module = 'system', ?string $ipAddress = null, $payload = null, ?int $tenantId = null, bool $platform = false)
    {
        return AuditLog::record(
            action: $action,
            module: $module,
            userId: $userId,
            userName: $userName,
            tenantId: $tenantId,
            payload: is_array($payload) ? $payload : (is_string($payload) ? json_decode($payload, true) : null),
            ipAddress: $ipAddress,
            platform: $platform
        );
    }
}

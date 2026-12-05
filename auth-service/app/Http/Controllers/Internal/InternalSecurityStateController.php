<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Services\MaintenanceModeService;
use App\Services\SharedSecurityStateService;
use Illuminate\Http\JsonResponse;

/**
 * Authoritative internal security state endpoint for downstream microservices.
 */
class InternalSecurityStateController extends Controller
{
    public function show(string $type, string $id, MaintenanceModeService $maintenanceService): JsonResponse
    {
        $type = strtolower(trim($type));

        return match ($type) {
            'tenant' => is_numeric($id) && ($state = SharedSecurityStateService::getTenantState((int) $id)) !== null
                ? response()->json(['status' => 'success', 'data' => $state])
                : response()->json(['status' => 'error', 'code' => 'NOT_FOUND', 'message' => 'Tenant state not found.'], 404),
            'user' => is_numeric($id) && ($state = SharedSecurityStateService::getUserState((int) $id)) !== null
                ? response()->json(['status' => 'success', 'data' => $state])
                : response()->json(['status' => 'error', 'code' => 'NOT_FOUND', 'message' => 'User state not found.'], 404),
            'session' => response()->json([
                'status' => 'success',
                'data' => [
                    'revoked' => SharedSecurityStateService::isSessionRevoked($id),
                    'sid' => $id,
                ],
            ]),
            'maintenance' => response()->json([
                'status' => 'success',
                'data' => $maintenanceService->getConfig(),
            ]),
            default => response()->json(['status' => 'error', 'code' => 'INVALID_ENTITY', 'message' => 'Unsupported security state type.'], 400),
        };
    }
}

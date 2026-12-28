<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace App\Http\Middleware;

use App\Models\Security\SecurityEvent;
use App\Services\UserAuthorizationService;
use App\Support\SchemaGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePlatformPermission
{
    /**
     * Handle an incoming request requiring one or more OR-separated platform permissions.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'code' => 'UNAUTHENTICATED',
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $requiredPermissions = array_values(array_filter(
            array_map('trim', explode('|', $permissions)),
            static fn (string $perm): bool => $perm !== ''
        ));

        foreach ($requiredPermissions as $permission) {
            if (UserAuthorizationService::hasPlatformPermission($user, $permission)) {
                return $next($request);
            }
        }

        try {
            if (SchemaGuard::hasTable('security_events')) {
                SecurityEvent::record(
                    eventType: 'platform_permission_denied',
                    ruleCode: 'SEC_PLATFORM_PERMISSION_DENIED',
                    summary: 'Forbidden: missing required platform permission ['.implode(' | ', $requiredPermissions).']',
                    severity: 'medium',
                    outcome: 'blocked',
                    confidence: 'confirmed',
                    userId: $user->id ?? null,
                    tenantId: $user->tenant_id ?? null,
                    request: $request,
                    metadata: [
                        'required_permissions' => $requiredPermissions,
                        'platform_roles' => UserAuthorizationService::getPlatformOperatorRoles($user),
                    ],
                    statusCode: 403
                );
            }
        } catch (\Throwable) {
            // Safe fall-through when forensic logging is unavailable
        }

        return response()->json([
            'success' => false,
            'status' => 'error',
            'code' => 'PLATFORM_PERMISSION_DENIED',
            'message' => 'Forbidden. Missing required platform permission: '.implode(' or ', $requiredPermissions).'.',
        ], 403);
    }
}

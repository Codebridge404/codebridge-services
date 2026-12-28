<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-27
 * Task: Platform Operator Control Plane & Internal Staff RBAC
 */

namespace App\Http\Middleware;

use App\Services\TenantAuthorizationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Platform Operator Permission Enforcement Middleware (Operations Service).
 *
 * Verifies that the authenticated caller holds at least one of the required
 * platform permissions (supports OR-separated `|` syntax, e.g.
 * `platform_permission:platform.reconciliation.manage|platform.reports.view`).
 */
class RequirePlatformPermission
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'status' => 'error',
                'code' => 'UNAUTHENTICATED',
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $jwtClaims = $request->attributes->get('jwt_claims');
        $context = TenantAuthorizationService::resolveAuthorizationContext(
            $request,
            $user,
            is_array($jwtClaims) ? $jwtClaims : null,
            false
        );

        if (empty($context['authorized'])) {
            return response()->json([
                'status' => 'error',
                'code' => $context['code'] ?? 'UNAUTHORIZED',
                'message' => $context['message'] ?? 'Forbidden.',
            ], (int) ($context['status'] ?? 403));
        }

        $request->attributes->set('auth_context', $context);

        $scopedRoles = is_array($context['roles'] ?? null) ? $context['roles'] : [];
        $primaryRole = (string) ($context['role'] ?? 'user');
        $isSuperAdmin = (bool) ($context['is_super_admin'] ?? false);

        if (! empty($context['tenant_id']) && empty($user->pendingTenantId)) {
            $user->pendingTenantId = (string) $context['tenant_id'];
        }
        $user->scopedRoles = $scopedRoles;
        $user->pendingRole = $primaryRole;
        $user->isPlatformSuperAdmin = (bool) ($context['is_platform_super_admin'] ?? false);
        $user->resolvedSuperAdmin = $isSuperAdmin;

        $required = [];
        foreach ($permissions as $segment) {
            foreach (explode('|', $segment) as $candidate) {
                $trimmed = trim($candidate);
                if ($trimmed !== '') {
                    $required[] = $trimmed;
                }
            }
        }
        $required = array_values(array_unique($required));

        if (empty($required)) {
            $allowed = ! empty($context['is_super_admin'])
                || ! empty($context['is_platform_super_admin'])
                || ! empty($context['is_platform_operator']);
        } else {
            $allowed = false;
            foreach ($required as $permission) {
                if (TenantAuthorizationService::hasPlatformPermission($context, $permission)) {
                    $allowed = true;
                    break;
                }
            }
        }

        if (! $allowed) {
            return response()->json([
                'status' => 'error',
                'code' => 'PLATFORM_PERMISSION_DENIED',
                'message' => 'Forbidden. You do not have the required platform permission to access this resource.',
                'required_permissions' => $required,
            ], 403);
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\System\UpdateMaintenanceRequest;
use App\Models\System\PlatformMaintenanceSetting;
use App\Services\MaintenanceModeService;
use App\Support\SchemaGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Platform Maintenance Mode & Scheduled Downtime Controller.
 */
class MaintenanceController extends Controller
{
    public function __construct(
        protected MaintenanceModeService $maintenanceService
    ) {}

    /**
     * Read current maintenance schedule & banner configuration (Super Admin).
     * GET /api/v1/super-admin/maintenance
     */
    public function show(): JsonResponse
    {
        return $this->successResponse(
            data: $this->maintenanceService->getConfig(),
            message: 'Maintenance configuration retrieved successfully.'
        );
    }

    /**
     * Update global maintenance schedule & mutation blocking policy (Super Admin).
     * PUT /api/v1/super-admin/maintenance
     */
    public function update(UpdateMaintenanceRequest $request): JsonResponse
    {
        $config = $this->maintenanceService->updateConfig(
            $request->validated(),
            $request->user()
        );

        $this->recordAuditLog(
            action: 'maintenance.updated',
            module: 'platform',
            entityType: PlatformMaintenanceSetting::class,
            entityId: 'global',
            payload: $config,
            details: $config['enabled']
                ? 'Platform maintenance mode configured (status: '.$config['status'].')'
                : 'Platform maintenance mode disabled'
        );

        return $this->successResponse(
            data: $config,
            message: 'Maintenance configuration updated successfully.'
        );
    }

    /**
     * Public maintenance banner status for frontend & POS terminals.
     * GET /api/v1/maintenance/status
     */
    public function publicStatus(Request $request): JsonResponse
    {
        return $this->successResponse(
            data: $this->maintenanceService->getConfig(),
            message: 'Maintenance status retrieved successfully.'
        );
    }

    /**
     * Emergency: Revoke all non-super-admin active sessions & tokens.
     * POST /api/v1/super-admin/lockdown/force-logout
     */
    public function forceLogoutAll(Request $request): JsonResponse
    {
        $actor = $request->user();
        $nonSuperAdminIds = DB::table('users')
            ->where('role', '!=', 'super_admin')
            ->pluck('id')
            ->all();

        $revokedTokens = 0;
        $revokedSessions = 0;

        if (! empty($nonSuperAdminIds)) {
            if (SchemaGuard::hasTable('personal_access_tokens')) {
                $revokedTokens = (int) DB::table('personal_access_tokens')
                    ->whereIn('tokenable_id', $nonSuperAdminIds)
                    ->delete();
            }
            if (SchemaGuard::hasTable('user_sessions')) {
                $revokedSessions = (int) DB::table('user_sessions')
                    ->whereIn('user_id', $nonSuperAdminIds)
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => now(), 'updated_at' => now()]);
            }
        }

        $this->recordAuditLog(
            action: 'lockdown.force_logout_all',
            module: 'security',
            entityType: PlatformMaintenanceSetting::class,
            entityId: 'global',
            payload: [
                'actor_id' => $actor?->id,
                'revoked_tokens' => $revokedTokens,
                'revoked_sessions' => $revokedSessions,
            ],
            details: "Emergency force logout executed ({$revokedTokens} tokens, {$revokedSessions} sessions revoked)."
        );

        return $this->successResponse(
            data: [
                'revoked_tokens' => $revokedTokens,
                'revoked_sessions' => $revokedSessions,
            ],
            message: 'All non-admin user sessions have been terminated.'
        );
    }

    /**
     * Emergency: Freeze or unfreeze all platform mutations/checkouts.
     * POST /api/v1/super-admin/lockdown/freeze-checkouts
     */
    public function toggleFreezeCheckouts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'freeze' => ['required', 'boolean'],
            'message' => ['nullable', 'string', 'max:255'],
        ]);

        $freeze = (bool) $validated['freeze'];
        $current = $this->maintenanceService->getConfig();
        $config = $this->maintenanceService->updateConfig([
            'enabled' => $freeze,
            'block_mutations' => $freeze,
            'message' => $freeze
                ? ($validated['message'] ?? 'Emergency checkout freeze is active. Read-only mode enabled.')
                : ($current['message'] ?? null),
        ], $request->user());

        $this->recordAuditLog(
            action: $freeze ? 'lockdown.freeze_checkouts' : 'lockdown.unfreeze_checkouts',
            module: 'platform',
            entityType: PlatformMaintenanceSetting::class,
            entityId: 'global',
            payload: $config,
            details: $freeze ? 'Emergency checkout freeze activated.' : 'Emergency checkout freeze lifted.'
        );

        return $this->successResponse(
            data: $config,
            message: $freeze ? 'All platform checkouts & mutations are frozen.' : 'Platform checkouts resumed.'
        );
    }

    /**
     * Emergency: Broadcast a platform-wide alert banner immediately.
     * POST /api/v1/super-admin/lockdown/broadcast
     */
    public function emergencyBroadcast(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:255'],
            'block_mutations' => ['nullable', 'boolean'],
        ]);

        $config = $this->maintenanceService->updateConfig([
            'enabled' => true,
            'block_mutations' => (bool) ($validated['block_mutations'] ?? false),
            'message' => $validated['message'],
        ], $request->user());

        $this->recordAuditLog(
            action: 'lockdown.emergency_broadcast',
            module: 'platform',
            entityType: PlatformMaintenanceSetting::class,
            entityId: 'global',
            payload: $config,
            details: 'Emergency platform broadcast sent: '.$validated['message']
        );

        return $this->successResponse(
            data: $config,
            message: 'Emergency broadcast banner published.'
        );
    }
}

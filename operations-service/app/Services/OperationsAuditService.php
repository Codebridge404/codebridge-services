<?php

namespace App\Services;

use App\Support\LogRedactor;
use App\Support\SchemaGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Centralized audit trail recorder for operations-service mutations
 * (catalog, products, categories, inventory, POS, finance).
 */
class OperationsAuditService
{
    /**
     * Record a redacted audit entry in operations-service's audit_logs table.
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public static function record(
        Request $request,
        string $action,
        string $module,
        string $auditableType,
        int|string|null $auditableId = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?int $tenantId = null,
        ?int $outletId = null
    ): void {
        if (! SchemaGuard::hasTable('audit_logs')) {
            return;
        }

        try {
            $user = $request->user();
            $userId = $user?->id ? (int) $user->id : null;
            $userName = $user?->name ?? $user?->email ?? 'System';
            $resolvedTenantId = $tenantId
                ?? (is_numeric($user?->tenant_id ?? null) ? (int) $user->tenant_id : null);

            $enrichedNew = array_merge(
                is_array($newValues) ? LogRedactor::sanitizeArray($newValues) : [],
                [
                    'module' => $module,
                    'tenant_id' => $resolvedTenantId,
                    'user_name' => $userName,
                    'source' => 'operations-service',
                ]
            );

            $redactedOld = is_array($oldValues) ? LogRedactor::sanitizeArray($oldValues) : null;

            DB::table('audit_logs')->insert([
                'user_id' => $userId,
                'outlet_id' => $outletId,
                'action' => $action,
                'auditable_type' => $auditableType,
                'auditable_id' => $auditableId !== null ? (string) $auditableId : null,
                'old_values' => $redactedOld !== null ? json_encode($redactedOld) : null,
                'new_values' => json_encode($enrichedNew),
                'ip_address' => $request->ip(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $request->attributes->set('_ops_audit_recorded', true);
        } catch (\Throwable) {
            // Audit logging must never break the primary operation
        }
    }
}

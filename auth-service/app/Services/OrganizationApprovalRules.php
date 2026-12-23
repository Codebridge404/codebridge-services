<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class OrganizationApprovalRules
{
    // The suggested rules become active only after the organization saves them.
    public const SUGGESTED = [
        ['domain' => 'purchase_orders', 'min_amount' => 500, 'required_role' => 'admin', 'require_dual_approval' => false],
        ['domain' => 'expenses', 'min_amount' => 250, 'required_role' => 'accountant', 'require_dual_approval' => false],
        ['domain' => 'leave_requests', 'min_amount' => 0, 'required_role' => 'outlet_manager', 'require_dual_approval' => false],
        ['domain' => 'pos_voids', 'min_amount' => 50, 'required_role' => 'supervisor', 'require_dual_approval' => true],
    ];

    public function saved(int $tenantId): array
    {
        $json = DB::table('organization_approval_rules')->where('tenant_id', $tenantId)->value('rules_json');

        return $json === null ? [] : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    public function matching(int $tenantId, string $domain, float $amount): ?array
    {
        return collect($this->saved($tenantId))
            ->where('domain', $domain)
            ->where('min_amount', '<=', round($amount, 2))
            ->sortByDesc('min_amount')->first();
    }
}

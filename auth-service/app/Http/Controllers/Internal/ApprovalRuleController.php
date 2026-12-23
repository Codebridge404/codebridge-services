<?php

namespace App\Http\Controllers\Internal;

use App\Services\OrganizationApprovalRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ApprovalRuleController
{
    public function __invoke(Request $request, OrganizationApprovalRules $rules): JsonResponse
    {
        $data = $request->validate([
            'tenant_id' => ['required', 'integer', 'min:1'],
            'domain' => ['required', 'in:expenses,purchase_orders,pos_voids'],
            'amount' => ['required', 'numeric', 'min:0'],
        ]);
        $tenant = DB::table('tenants')->where('id', $data['tenant_id'])->whereIn('status', ['active', 'trial'])->first();
        abort_unless($tenant !== null, 403);

        return response()->json(['status' => 'success', 'data' => [
            'tenant_id' => $tenant->id,
            'domain' => $data['domain'],
            'rule' => $rules->matching($tenant->id, $data['domain'], $data['amount']),
        ]]);
    }
}

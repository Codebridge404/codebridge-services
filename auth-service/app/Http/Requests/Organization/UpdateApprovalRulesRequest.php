<?php

namespace App\Http\Requests\Organization;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateApprovalRulesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'rules' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'rules.*.domain' => ['required', 'in:purchase_orders,expenses,leave_requests,pos_voids'],
            'rules.*.min_amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999.99'],
            'rules.*.required_role' => ['required', 'string', 'max:50'],
            'rules.*.require_dual_approval' => ['nullable', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $seen = [];
            foreach ($this->input('rules') as $i => $rule) {
                $domain = $rule['domain'];
                $threshold = (int) round($rule['min_amount'] * 100);
                if (isset($seen[$domain][$threshold]) || ($domain === 'leave_requests' && $threshold !== 0)) {
                    $validator->errors()->add("rules.$i.min_amount", 'Use a unique threshold per domain and zero for leave.');
                }
                $seen[$domain][$threshold] = true;
                $roles = match ($domain) {
                    'purchase_orders' => ['outlet_manager', 'inventory_clerk'],
                    'expenses' => ['accountant'],
                    'leave_requests' => ['outlet_manager', 'accountant'],
                    'pos_voids' => ['supervisor', 'store_manager', 'outlet_manager'],
                };
                if (! in_array($rule['required_role'], [...$roles, 'organization', 'organization_owner', 'owner', 'admin', 'tenant_admin', 'super_admin'], true)) {
                    $validator->errors()->add("rules.$i.required_role", 'Select a role authorized for this workflow.');
                }
            }
        }];
    }
}

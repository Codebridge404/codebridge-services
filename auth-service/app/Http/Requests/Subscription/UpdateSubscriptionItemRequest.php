<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - Update Subscription FormRequest
 */

namespace App\Http\Requests\Subscription;

use App\Models\Subscription\SaasSubscription;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateSubscriptionItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::forUser($this->user())->allows('create', SaasSubscription::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'vendor_domain' => ['nullable', 'string', 'max:190'],
            'logo_url' => ['nullable', 'string', 'max:500'],
            'catalog_id' => ['nullable', 'integer', 'exists:saas_subscription_catalog,id'],
            'outlet_id' => ['nullable', 'integer'],
            'category' => ['nullable', 'string', 'max:80'],
            'amount' => ['sometimes', 'required', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'billing_interval' => ['sometimes', 'required', 'in:weekly,monthly,quarterly,annual'],
            'start_date' => ['sometimes', 'required', 'date'],
            'next_renewal_date' => ['nullable', 'date'],
            'trial_ends_at' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'max:80'],
            'seats_purchased' => ['nullable', 'integer', 'min:1'],
            'seats_assigned' => ['nullable', 'integer', 'min:0'],
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'status' => ['nullable', 'in:active,trial,paused,cancelled,expired'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'tenant_id' => ['missing'],
            'user_id' => ['missing'],
            'is_paid' => ['missing'],
            'plan_id' => ['missing'],
            'plan' => ['missing'],
            'plan_name' => ['missing'],
        ];
    }
}

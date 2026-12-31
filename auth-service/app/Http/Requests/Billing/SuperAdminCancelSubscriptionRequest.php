<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class SuperAdminCancelSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'mode' => ['required', 'in:period_end,immediate'],
            'reason' => ['required', 'string', 'max:100'],
            'feedback' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['required', 'accepted'],
        ];
    }
}

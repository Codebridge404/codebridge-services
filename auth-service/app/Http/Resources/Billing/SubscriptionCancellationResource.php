<?php

namespace App\Http\Resources\Billing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class SubscriptionCancellationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sub = $this->resource;
        $now = now()->utc();
        $status = strtolower((string) ($sub->status ?? ''));
        $cancelAtEnd = (bool) ($sub->cancel_at_period_end ?? false);
        $expiresAt = ! empty($sub->expires_at) ? Carbon::parse($sub->expires_at)->utc() : null;
        $hasFutureExpiry = $expiresAt !== null && $expiresAt->gt($now);

        return [
            'id' => (int) $sub->id,
            'uuid' => (string) $sub->uuid,
            'plan_id' => $sub->plan_id !== null ? (int) $sub->plan_id : null,
            'plan_name' => $sub->plan_name,
            'plan_type' => $sub->plan_type ?? null,
            'status' => $status,
            'billing_cycle' => $sub->billing_cycle ?? 'monthly',
            'agreed_price' => (float) ($sub->agreed_price ?? 0),
            'currency' => (string) ($sub->currency ?? 'USD'),
            'cancel_at_period_end' => $cancelAtEnd,
            'cancel_requested_at' => ! empty($sub->cancel_requested_at)
                ? Carbon::parse($sub->cancel_requested_at)->utc()->toIso8601String()
                : null,
            'cancellation_reason' => $sub->cancellation_reason ?? null,
            'cancelled_at' => ! empty($sub->cancelled_at)
                ? Carbon::parse($sub->cancelled_at)->utc()->toIso8601String()
                : null,
            'expires_at' => $expiresAt?->toIso8601String(),
            'available_actions' => [
                'can_cancel' => $status === 'active' && ! $cancelAtEnd && $hasFutureExpiry,
                'can_resume' => $status === 'active' && $cancelAtEnd && $hasFutureExpiry,
                'can_resubscribe' => in_array($status, ['cancelled', 'expired', 'suspended'], true),
            ],
        ];
    }
}

<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - SaaS Subscription API Resource
 */

namespace App\Http\Resources\Subscription;

use App\Services\Subscription\SpendForecastService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaasSubscriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $forecast = app(SpendForecastService::class);
        $amount = (float) $this->amount;
        $interval = (string) $this->billing_interval;
        $monthlyEquivalent = $forecast->toMonthlyAmount($amount, $interval);

        $daysUntilRenewal = $this->next_renewal_date
            ? (int) Carbon::today()->diffInDays(Carbon::parse($this->next_renewal_date)->startOfDay(), false)
            : null;

        return [
            'id' => (int) $this->id,
            'uuid' => (string) $this->uuid,
            'tenant_id' => (int) $this->tenant_id,
            'outlet_id' => $this->outlet_id !== null ? (int) $this->outlet_id : null,
            'catalog_id' => $this->catalog_id !== null ? (int) $this->catalog_id : null,
            'name' => (string) $this->name,
            'vendor_domain' => $this->vendor_domain,
            'logo_url' => $this->logo_url,
            'category' => (string) $this->category,
            'amount' => round($amount, 2),
            'monthly_equivalent' => $monthlyEquivalent,
            'currency' => (string) $this->currency,
            'billing_interval' => $interval,
            'billing_anchor_day' => $this->billing_anchor_day,
            'start_date' => $this->start_date ? Carbon::parse($this->start_date)->toDateString() : null,
            'next_renewal_date' => $this->next_renewal_date ? Carbon::parse($this->next_renewal_date)->toDateString() : null,
            'days_until_renewal' => $daysUntilRenewal,
            'trial_ends_at' => $this->trial_ends_at ? Carbon::parse($this->trial_ends_at)->toDateString() : null,
            'payment_method' => $this->payment_method,
            'seats_purchased' => (int) $this->seats_purchased,
            'seats_assigned' => (int) $this->seats_assigned,
            'rating' => $this->rating !== null ? (int) $this->rating : null,
            'status' => (string) $this->status,
            'notes' => $this->notes,
            'cancellation_url' => $this->catalog?->cancellation_url,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

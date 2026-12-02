<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 2 - Optimization Insights & Seat Utilization Service
 */

namespace App\Services\Subscription;

use App\Models\Subscription\SaasSubscription;
use App\Models\Subscription\SaasSubscriptionPriceHistory;
use Illuminate\Support\Collection;

class OptimizationInsightsService
{
    public function __construct(protected SpendForecastService $forecastService) {}

    /**
     * Analyze tenant subscriptions for duplicate categories, ghost tools, seat waste, and price hikes.
     *
     * @param  Collection<int, SaasSubscription>  $subscriptions
     * @return array<string, mixed>
     */
    public function analyze(int $tenantId, Collection $subscriptions): array
    {
        $active = $subscriptions->filter(fn ($s) => in_array($s->status, ['active', 'trial'], true));
        $potentialAnnualSavings = 0.0;

        // 1. Duplicate tools in identical categories
        $duplicates = [];
        $byCategory = $active->groupBy(fn ($s) => $s->category ?: 'Uncategorized');
        foreach ($byCategory as $category => $items) {
            if ($items->count() < 2) {
                continue;
            }
            $sorted = $items->sortByDesc(fn ($s) => $this->forecastService->toMonthlyAmount((float) $s->amount, (string) $s->billing_interval))->values();
            $redundantMonthly = $sorted->slice(1)->sum(fn ($s) => $this->forecastService->toMonthlyAmount((float) $s->amount, (string) $s->billing_interval));
            $annualSave = round($redundantMonthly * 12, 2);
            $potentialAnnualSavings += $annualSave;

            $duplicates[] = [
                'category' => $category,
                'tool_count' => $items->count(),
                'tools' => $sorted->map(fn ($s) => [
                    'id' => $s->id,
                    'uuid' => $s->uuid,
                    'name' => $s->name,
                    'monthly_equivalent' => $this->forecastService->toMonthlyAmount((float) $s->amount, (string) $s->billing_interval),
                ])->values()->all(),
                'potential_annual_savings' => $annualSave,
            ];
        }

        // 2. Ghost software (rating < 3)
        $ghostSoftware = [];
        foreach ($active as $sub) {
            if ($sub->rating !== null && (int) $sub->rating < 3) {
                $monthly = $this->forecastService->toMonthlyAmount((float) $sub->amount, (string) $sub->billing_interval);
                $annualSave = round($monthly * 12, 2);
                $potentialAnnualSavings += $annualSave;

                $ghostSoftware[] = [
                    'id' => $sub->id,
                    'uuid' => $sub->uuid,
                    'name' => $sub->name,
                    'category' => $sub->category,
                    'rating' => (int) $sub->rating,
                    'monthly_equivalent' => $monthly,
                    'potential_annual_savings' => $annualSave,
                ];
            }
        }

        // 3. Seat & license utilization (#15)
        $seatUtilization = [];
        foreach ($active as $sub) {
            $purchased = max(1, (int) $sub->seats_purchased);
            $assigned = max(0, (int) $sub->seats_assigned);
            $unassigned = max(0, $purchased - $assigned);
            $monthly = $this->forecastService->toMonthlyAmount((float) $sub->amount, (string) $sub->billing_interval);
            $costPerActiveSeat = $assigned > 0 ? round($monthly / $assigned, 2) : $monthly;
            $wastedMonthly = $purchased > 0 ? round(($monthly / $purchased) * $unassigned, 2) : 0.0;
            $utilizationPct = round(min(100, ($assigned / $purchased) * 100), 1);

            if ($unassigned > 0 && $purchased > 1) {
                $potentialAnnualSavings += round($wastedMonthly * 12, 2);
            }

            $seatUtilization[] = [
                'id' => $sub->id,
                'uuid' => $sub->uuid,
                'name' => $sub->name,
                'seats_purchased' => $purchased,
                'seats_assigned' => $assigned,
                'unassigned_seats' => $unassigned,
                'utilization_pct' => $utilizationPct,
                'cost_per_active_seat' => $costPerActiveSeat,
                'wasted_monthly_cost' => $wastedMonthly,
                'over_provisioned' => $unassigned > 0 && $purchased > 1,
            ];
        }

        // 4. Recent price hikes (variance_pct > 0)
        $priceHikes = SaasSubscriptionPriceHistory::query()
            ->with('subscription:id,uuid,name,category')
            ->where('tenant_id', $tenantId)
            ->where('variance_pct', '>', 0)
            ->orderByDesc('recorded_at')
            ->limit(20)
            ->get()
            ->map(fn ($h) => [
                'id' => $h->id,
                'subscription_id' => $h->saas_subscription_id,
                'subscription_uuid' => $h->subscription?->uuid,
                'subscription_name' => $h->subscription?->name ?? 'Unknown',
                'old_amount' => (float) $h->old_amount,
                'new_amount' => (float) $h->new_amount,
                'currency' => $h->currency,
                'variance_pct' => (float) $h->variance_pct,
                'source' => $h->source,
                'recorded_at' => $h->recorded_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'total_potential_annual_savings' => round($potentialAnnualSavings, 2),
            'duplicates' => $duplicates,
            'ghost_software' => $ghostSoftware,
            'seat_utilization' => $seatUtilization,
            'over_provisioned_count' => collect($seatUtilization)->where('over_provisioned', true)->count(),
            'price_hikes' => $priceHikes,
        ];
    }
}

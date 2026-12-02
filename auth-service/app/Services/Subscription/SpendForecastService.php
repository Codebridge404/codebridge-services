<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - Spend Runway & 12-Month Forecast Service
 */

namespace App\Services\Subscription;

use App\Models\Subscription\SaasSubscription;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class SpendForecastService
{
    public function __construct(protected RenewalDateEngine $renewalEngine) {}

    /**
     * Normalize a subscription amount to its monthly equivalent.
     */
    public function toMonthlyAmount(float $amount, string $interval): float
    {
        return match ($interval) {
            'weekly' => round($amount * (52 / 12), 2),
            'quarterly' => round($amount / 3, 2),
            'annual' => round($amount / 12, 2),
            default => round($amount, 2),
        };
    }

    /**
     * Build executive KPI summary, category breakdown, and 12-month forward forecast.
     *
     * @param  Collection<int, SaasSubscription>  $subscriptions
     * @return array<string, mixed>
     */
    public function buildDashboardSummary(Collection $subscriptions): array
    {
        $activeSubs = $subscriptions->filter(fn ($s) => in_array($s->status, ['active', 'trial'], true));
        $billableSubs = $subscriptions->filter(fn ($s) => $s->status === 'active');

        $monthlyBurn = 0.0;
        $totalSeatsPurchased = 0;
        $totalSeatsAssigned = 0;
        $categoryTotals = [];
        $paymentMethodTotals = [];

        foreach ($billableSubs as $sub) {
            $monthly = $this->toMonthlyAmount((float) $sub->amount, (string) $sub->billing_interval);
            $monthlyBurn += $monthly;

            $category = (string) ($sub->category ?: 'Uncategorized');
            $categoryTotals[$category] = ($categoryTotals[$category] ?? 0.0) + $monthly;

            $method = (string) ($sub->payment_method ?: 'Unspecified');
            $paymentMethodTotals[$method] = ($paymentMethodTotals[$method] ?? 0.0) + $monthly;
        }

        foreach ($activeSubs as $sub) {
            $totalSeatsPurchased += max(0, (int) $sub->seats_purchased);
            $totalSeatsAssigned += max(0, (int) $sub->seats_assigned);
        }

        $monthlyBurn = round($monthlyBurn, 2);
        $annualizedSpend = round($monthlyBurn * 12, 2);
        $avgSeatCost = $totalSeatsPurchased > 0 ? round($monthlyBurn / $totalSeatsPurchased, 2) : 0.0;

        $categoryBreakdown = collect($categoryTotals)
            ->map(fn ($total, $category) => [
                'category' => $category,
                'monthly_amount' => round($total, 2),
                'percentage' => $monthlyBurn > 0 ? round(($total / $monthlyBurn) * 100, 1) : 0.0,
            ])
            ->sortByDesc('monthly_amount')
            ->values()
            ->all();

        $paymentMethodBreakdown = collect($paymentMethodTotals)
            ->map(fn ($total, $method) => [
                'payment_method' => $method,
                'monthly_amount' => round($total, 2),
            ])
            ->sortByDesc('monthly_amount')
            ->values()
            ->all();

        $forecast12Months = $this->buildTwelveMonthForecast($billableSubs);

        return [
            'kpis' => [
                'monthly_burn' => $monthlyBurn,
                'annualized_spend' => $annualizedSpend,
                'active_count' => $activeSubs->count(),
                'trial_count' => $subscriptions->where('status', 'trial')->count(),
                'total_seats_purchased' => $totalSeatsPurchased,
                'total_seats_assigned' => $totalSeatsAssigned,
                'average_seat_cost' => $avgSeatCost,
            ],
            'category_breakdown' => $categoryBreakdown,
            'payment_method_breakdown' => $paymentMethodBreakdown,
            'forecast_12_months' => $forecast12Months,
        ];
    }

    /**
     * Project cashflow for the next 12 calendar months based on actual renewal dates.
     *
     * @param  Collection<int, SaasSubscription>  $billableSubs
     * @return list<array<string, mixed>>
     */
    public function buildTwelveMonthForecast(Collection $billableSubs): array
    {
        $startMonth = Carbon::today()->startOfMonth();
        $buckets = [];

        for ($i = 0; $i < 12; $i++) {
            $m = $startMonth->copy()->addMonthsNoOverflow($i);
            $key = $m->format('Y-m');
            $buckets[$key] = [
                'month' => $key,
                'label' => $m->format('M Y'),
                'projected_cashflow' => 0.0,
                'normalized_burn' => 0.0,
                'renewal_count' => 0,
            ];
        }

        $windowEnd = $startMonth->copy()->addMonthsNoOverflow(12)->subDay();

        foreach ($billableSubs as $sub) {
            $amount = (float) $sub->amount;
            $monthly = $this->toMonthlyAmount($amount, (string) $sub->billing_interval);
            foreach ($buckets as $key => $bucket) {
                $buckets[$key]['normalized_burn'] = round($buckets[$key]['normalized_burn'] + $monthly, 2);
            }

            if (empty($sub->next_renewal_date)) {
                continue;
            }

            $cursor = Carbon::parse($sub->next_renewal_date)->startOfDay();
            $anchor = $sub->billing_anchor_day ?: $cursor->day;
            $guard = 0;

            while ($cursor->lessThanOrEqualTo($windowEnd) && $guard < 60) {
                $key = $cursor->format('Y-m');
                if (isset($buckets[$key])) {
                    $buckets[$key]['projected_cashflow'] = round($buckets[$key]['projected_cashflow'] + $amount, 2);
                    $buckets[$key]['renewal_count']++;
                }
                $cursor = $this->renewalEngine->calculateNextDate($cursor, (string) $sub->billing_interval, $anchor);
                $guard++;
            }
        }

        return array_values($buckets);
    }
}

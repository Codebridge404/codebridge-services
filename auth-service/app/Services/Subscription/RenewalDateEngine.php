<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - Deterministic Next Renewal Date Engine
 */

namespace App\Services\Subscription;

use Carbon\Carbon;
use Carbon\CarbonInterface;

class RenewalDateEngine
{
    public const VALID_INTERVALS = ['weekly', 'monthly', 'quarterly', 'annual'];

    /**
     * Calculate the next renewal date from a given cycle date, preserving the
     * original billing anchor day across shorter months (e.g. Jan 31 -> Feb 28 -> Mar 31).
     */
    public function calculateNextDate(
        CarbonInterface|string $fromDate,
        string $interval,
        ?int $anchorDay = null
    ): Carbon {
        $date = Carbon::parse($fromDate)->startOfDay();
        $anchor = $anchorDay ?? $date->day;

        return match ($interval) {
            'weekly' => $date->copy()->addWeek(),
            'quarterly' => $this->addMonthsNormalized($date, 3, $anchor),
            'annual' => $this->addMonthsNormalized($date, 12, $anchor),
            default => $this->addMonthsNormalized($date, 1, $anchor),
        };
    }

    /**
     * Advance a start date deterministically until the renewal date is >= referenceDate.
     */
    public function nextUpcomingDate(
        CarbonInterface|string $startDate,
        string $interval,
        ?int $anchorDay = null,
        ?CarbonInterface $referenceDate = null
    ): Carbon {
        $ref = ($referenceDate ? Carbon::parse($referenceDate) : Carbon::today())->startOfDay();
        $current = Carbon::parse($startDate)->startOfDay();
        $anchor = $anchorDay ?? $current->day;

        if ($current->greaterThanOrEqualTo($ref)) {
            return $current;
        }

        // Guard against pathological loops on very old dates
        $guard = 0;
        while ($current->lessThan($ref) && $guard < 600) {
            $current = $this->calculateNextDate($current, $interval, $anchor);
            $guard++;
        }

        return $current;
    }

    /**
     * Add months without Carbon overflow drift while clamping to target month length.
     */
    protected function addMonthsNormalized(Carbon $date, int $months, int $anchorDay): Carbon
    {
        $targetMonth = $date->copy()->startOfMonth()->addMonthsNoOverflow($months);
        $clampedDay = min($anchorDay, $targetMonth->daysInMonth);

        return $targetMonth->setDay($clampedDay);
    }
}

<?php

namespace App\Services\SmokeTest;

final class Readiness
{
    public const STATUSES = ['pending', 'in_progress', 'passed', 'failed', 'blocked', 'retest', 'skipped'];

    public const OPEN = ['pending', 'in_progress', 'retest'];

    public static function calculate(iterable $items): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        $blocking = $review = $unfinished = [];
        $attempts = 0;
        foreach ($items as $item) {
            $result = $item->latest;
            $status = $result?->status ?? 'pending';
            $counts[$status]++;
            $attempts += $result?->attempt ?? 0;
            if ($item->priority === 'P0' && $status !== 'passed') {
                $blocking[] = $item->code;
            }
            if ($item->priority === 'P1' && in_array($status, ['failed', 'blocked', 'skipped'], true)) {
                $review[] = $item->code;
            }
            if (in_array($status, self::OPEN, true)) {
                $unfinished[] = $item->code;
            }
        }
        $total = array_sum($counts);
        $complete = $total > 0 && ! $unfinished;
        $readiness = $blocking ? 'blocked' : (! $complete ? 'incomplete' : ($review ? 'review' : 'ready'));

        return compact('counts', 'total', 'attempts', 'blocking', 'review', 'unfinished', 'complete', 'readiness') + [
            'passed_percent' => $total ? round(100 * $counts['passed'] / $total, 2) : null,
            'failed_percent' => $total ? round(100 * $counts['failed'] / $total, 2) : null,
        ];
    }
}

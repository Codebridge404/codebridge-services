<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class OrganizationReport
{
    public const TIMEZONE = 'Asia/Phnom_Penh';

    public function body(object $report, CarbonImmutable $day): string
    {
        $end = $day->startOfDay();
        $start = match ($report->frequency) {
            'daily' => $end->subDay(),
            'weekly' => $end->subWeek(),
            'monthly' => $end->subMonthNoOverflow(),
        };
        $tenant = (int) $report->tenant_id;
        $ids = json_decode($report->outlet_ids ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $uuids = [];
        if ($ids) {
            $uuids = DB::table('outlets')->where('tenant_id', $tenant)->whereIn('id', $ids)
                ->whereNotNull('uuid')->pluck('uuid')->all();
            if (count($uuids) !== count($ids)) {
                throw new RuntimeException('Report outlet mapping is incomplete.');
            }
        }
        $lines = [$report->name, $start->toDateString().' through '.$end->subDay()->toDateString().' ('.self::TIMEZONE.')', ''];
        if (in_array($report->report_type, ['executive_kpi', 'staff_attendance'], true)) {
            $attendance = DB::table('attendances')->where('tenant_id', $tenant)
                ->when($ids, fn ($q) => $q->whereIn('outlet_id', $ids))
                ->where('date', '>=', $start->toDateString())->where('date', '<', $end->toDateString())
                ->groupBy('status')->selectRaw('status, COUNT(*) as entries')->get();
            $lines[] = 'Attendance entries: '.$attendance->sum('entries');
            foreach ($attendance as $entry) {
                $lines[] = $entry->status.': '.$entry->entries;
            }
        }
        if ($report->report_type === 'staff_attendance') {
            return implode("\n", $lines);
        }

        $token = config('services.internal.token');
        if (! $token) {
            throw new RuntimeException('Missing operations service credentials.');
        }
        $response = Http::acceptJson()->withoutRedirecting()->timeout(10)->withHeaders(array_filter([
            'X-Internal-Service-Token' => $token, 'X-App-Key' => config('services.internal.operations_app_key'),
        ]))->post(config('services.internal.operations_url').'/internal/organization-report', [
            'tenant_id' => $tenant, 'report_type' => $report->report_type, 'outlet_uuids' => $uuids,
            'from' => $start->utc()->toDateTimeString(), 'until' => $end->utc()->toDateTimeString(),
        ]);
        $summary = $response->json('data');
        if (! $response->ok() || $response->json('status') !== 'success' || $response->json('tenant_id') !== $tenant || ! is_array($summary)
            || ($report->report_type !== 'inventory_alerts' && ! is_array($summary['sales'] ?? null))
            || ($report->report_type !== 'sales_summary' && ! isset($summary['low_stock_count'], $summary['low_stock']))) {
            throw new RuntimeException('Operations report unavailable.');
        }
        if (isset($summary['sales'])) {
            $lines[] = 'Completed sales: '.array_sum(array_column($summary['sales'], 'transactions'));
            foreach ($summary['sales'] as $row) {
                $lines[] = sprintf('%s %.2f revenue, %.2f discounts (%d sales)', $row['currency'], $row['revenue'], $row['discounts'], $row['transactions']);
            }
        }
        if (isset($summary['low_stock_count'])) {
            $lines[] = 'Currently at or below reorder point: '.$summary['low_stock_count'].' (up to 25 listed)';
            foreach ($summary['low_stock'] as $row) {
                $lines[] = sprintf('%s: %s on hand, reorder at %s', $row['sku'], $row['quantity'], $row['threshold']);
            }
        }

        return implode("\n", $lines);
    }
}

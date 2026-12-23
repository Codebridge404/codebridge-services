<?php

namespace App\Console\Commands;

use App\Jobs\SendOrganizationReport;
use App\Services\OrganizationReport;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SendOrganizationReports extends Command
{
    protected $signature = 'organization:send-reports';

    protected $description = 'Queue due organization email reports in Phnom Penh time';

    public function handle(): int
    {
        $now = CarbonImmutable::now(OrganizationReport::TIMEZONE);
        DB::table('organization_scheduled_reports')->where('is_active', true)
            ->whereIn('tenant_id', DB::table('tenants')->select('id')->whereIn('status', ['active', 'trial']))
            ->where('send_time', '<=', $now->format('H:i'))
            ->where(fn ($q) => $q->whereNull('last_sent_at')->orWhere('last_sent_at', '<', $now->startOfDay()->utc()))
            ->where(function ($q) use ($now) {
                $q->where('frequency', 'daily')
                    ->orWhere(fn ($w) => $w->where('frequency', 'weekly')->whereRaw('COALESCE(day_of_week, 1) = ?', [$now->dayOfWeek]));
                if ($now->day === 1) {
                    $q->orWhere('frequency', 'monthly');
                }
            })
            ->select('id', 'uuid', 'created_at', 'send_time')->chunkById(100, function ($reports) use ($now) {
                foreach ($reports as $report) {
                    if ($report->created_at && CarbonImmutable::parse($report->created_at, 'UTC')->gt($now->setTimeFromTimeString($report->send_time))) {
                        continue;
                    }
                    SendOrganizationReport::dispatch($report->uuid, $now->toDateString());
                }
            });

        return self::SUCCESS;
    }
}

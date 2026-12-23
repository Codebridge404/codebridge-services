<?php

namespace App\Jobs;

use App\Services\OrganizationReport;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

final class SendOrganizationReport implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 3600;

    public int $tries = 3;

    public int $backoff = 120;

    public function __construct(public string $uuid, public string $date) {}

    public function uniqueId(): string
    {
        return $this->uuid;
    }

    public function handle(OrganizationReport $builder): void
    {
        $day = CarbonImmutable::parse($this->date, OrganizationReport::TIMEZONE)->startOfDay();
        $query = DB::table('organization_scheduled_reports')->where('uuid', $this->uuid)->where('is_active', true)
            ->whereIn('tenant_id', DB::table('tenants')->select('id')->whereIn('status', ['active', 'trial']))
            ->where(fn ($q) => $q->whereNull('last_sent_at')->orWhere('last_sent_at', '<', $day->utc()));
        $report = $query->first();
        if (! $report) {
            return;
        }
        $body = $builder->body($report, $day);
        $recipients = json_decode($report->recipients, true, flags: JSON_THROW_ON_ERROR);
        if (! $query->exists()) {
            return;
        }
        $sent = Mail::raw($body, fn ($mail) => $mail->bcc($recipients)->subject($report->name));
        if (! $sent) {
            throw new RuntimeException('Report delivery was cancelled.');
        }
        $query->update(['last_sent_at' => now(), 'updated_at' => now()]);
    }
}

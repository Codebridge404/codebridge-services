<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 2 - iCalendar (.ics) Feed Generator
 */

namespace App\Services\Subscription;

use App\Models\Subscription\SaasSubscription;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class IcsCalendarService
{
    /**
     * Generate an RFC 5545 iCalendar feed for active/trial subscription renewals.
     *
     * @param  Collection<int, SaasSubscription>  $subscriptions
     */
    public function generateFeed(Collection $subscriptions, string $tenantName = 'CodeBridges'): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//CodeBridges//Subscription Tracker//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.$this->escapeText("{$tenantName} SaaS Renewals"),
        ];

        $dtStamp = gmdate('Ymd\THis\Z');

        foreach ($subscriptions as $sub) {
            if (! in_array($sub->status, ['active', 'trial'], true) || empty($sub->next_renewal_date)) {
                continue;
            }

            $date = Carbon::parse($sub->next_renewal_date);
            $dtStart = $date->format('Ymd');
            $dtEnd = $date->copy()->addDay()->format('Ymd');
            $summary = "{$sub->name} Renewal ({$sub->currency} {$sub->amount})";
            $desc = "Category: {$sub->category} | Interval: {$sub->billing_interval} | Seats: {$sub->seats_assigned}/{$sub->seats_purchased}";

            $lines[] = 'BEGIN:VEVENT';
            $lines[] = "UID:sub-{$sub->uuid}@codebridges.app";
            $lines[] = "DTSTAMP:{$dtStamp}";
            $lines[] = "DTSTART;VALUE=DATE:{$dtStart}";
            $lines[] = "DTEND;VALUE=DATE:{$dtEnd}";
            $lines[] = 'SUMMARY:'.$this->escapeText($summary);
            $lines[] = 'DESCRIPTION:'.$this->escapeText($desc);
            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", $lines)."\r\n";
    }

    protected function escapeText(string $text): string
    {
        return str_replace(
            ['\\', ';', ',', "\r\n", "\n"],
            ['\\\\', '\;', '\,', '\\n', '\\n'],
            $text
        );
    }
}

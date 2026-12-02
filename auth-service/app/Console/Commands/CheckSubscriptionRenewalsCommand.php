<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - Automated Renewal & Trial Expiration Alert Command
 */

namespace App\Console\Commands;

use App\Models\Subscription\SaasSubscription;
use App\Models\Subscription\SaasSubscriptionNotificationLog;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class CheckSubscriptionRenewalsCommand extends Command
{
    protected $signature = 'subscription:check-renewals {--dry-run : Preview alerts without persisting logs}';

    protected $description = 'Scan SaaS subscriptions for 14/7/3/1-day renewal and trial expiration alerts with Redis idempotency.';

    private const ALERT_OFFSETS = [
        14 => 'renewal_14d',
        7 => 'renewal_7d',
        3 => 'renewal_3d',
        1 => 'renewal_1d',
    ];

    public function handle(): int
    {
        $today = Carbon::today();
        $dryRun = (bool) $this->option('dry-run');
        $dispatched = 0;

        foreach (self::ALERT_OFFSETS as $days => $alertType) {
            $targetDate = $today->copy()->addDays($days)->toDateString();

            $subs = SaasSubscription::query()
                ->where('status', 'active')
                ->whereDate('next_renewal_date', $targetDate)
                ->get();

            foreach ($subs as $sub) {
                if ($this->dispatchAlert($sub, $alertType, $targetDate, $dryRun)) {
                    $dispatched++;
                }
            }
        }

        // Trial expirations within 3 days or 1 day
        foreach ([3, 1] as $days) {
            $targetDate = $today->copy()->addDays($days)->toDateString();
            $trials = SaasSubscription::query()
                ->where('status', 'trial')
                ->whereDate('trial_ends_at', $targetDate)
                ->get();

            foreach ($trials as $sub) {
                if ($this->dispatchAlert($sub, 'trial_expiry', $targetDate, $dryRun)) {
                    $dispatched++;
                }
            }
        }

        $this->info("Subscription renewal check completed. Alerts dispatched: {$dispatched}");

        return self::SUCCESS;
    }

    protected function dispatchAlert(SaasSubscription $sub, string $alertType, string $targetDate, bool $dryRun): bool
    {
        $idempotencyKey = "sub_alert:{$sub->tenant_id}:{$sub->id}:{$alertType}:{$targetDate}";

        if ($dryRun) {
            $this->line("[DRY-RUN] {$idempotencyKey} ({$sub->name})");

            return true;
        }

        $acquired = true;
        try {
            $acquired = Cache::add($idempotencyKey, true, now()->addDays(30));
        } catch (\Throwable) {
            // Fall back to DB unique key if Redis is unavailable
            $acquired = true;
        }

        if (! $acquired) {
            return false;
        }

        $existing = SaasSubscriptionNotificationLog::where('idempotency_key', $idempotencyKey)->exists();
        if ($existing) {
            return false;
        }

        SaasSubscriptionNotificationLog::create([
            'tenant_id' => $sub->tenant_id,
            'saas_subscription_id' => $sub->id,
            'channel' => 'in_app',
            'alert_type' => $alertType,
            'target_date' => $targetDate,
            'idempotency_key' => $idempotencyKey,
            'status' => 'sent',
            'payload' => [
                'subscription_uuid' => $sub->uuid,
                'name' => $sub->name,
                'amount' => $sub->amount,
                'currency' => $sub->currency,
                'target_date' => $targetDate,
            ],
            'sent_at' => now(),
        ]);

        return true;
    }
}

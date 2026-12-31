<?php

namespace App\Console\Commands;

use App\Services\Billing\PlatformBillingReminderService;
use App\Services\Billing\PlatformSubscriptionPaymentService;
use Illuminate\Console\Command;

class ReconcilePlatformBillingCommand extends Command
{
    protected $signature = 'billing:reconcile-subscriptions {--grace-days=14 : Grace period days before suspending past_due subscriptions}';

    protected $description = 'Expire stale pending subscription payments and apply grace-period/suspension rules';

    public function handle(PlatformSubscriptionPaymentService $billingService, PlatformBillingReminderService $reminders): int
    {
        $graceDays = max(1, (int) $this->option('grace-days'));
        $result = $billingService->reconcilePendingAndExpired($graceDays);
        $remindersSent = $reminders->sendUpcoming();

        $this->info(sprintf(
            'Billing reconciliation complete: expired_payments=%d, cancelled=%d, past_due=%d, suspended=%d, reminders_sent=%d',
            $result['expired_payments'],
            $result['cancelled'] ?? 0,
            $result['past_due'],
            $result['suspended'],
            $remindersSent
        ));

        return self::SUCCESS;
    }
}

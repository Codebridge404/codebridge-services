<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 4 - Post-Trial 14-Day Free Forever Rollover Command
 */

namespace App\Console\Commands;

use App\Services\Billing\PlatformSubscriptionPaymentService;
use Illuminate\Console\Command;

class SubscriptionTrialRolloverCommand extends Command
{
    protected $signature = 'subscription:trial-rollover';

    protected $description = 'Transition expired trial tenants to the Free Forever tier without locking accounts.';

    public function handle(PlatformSubscriptionPaymentService $billing): int
    {
        $updated = $billing->rollOverExpiredTrials();

        $this->info("Trial rollover completed. Transitioned to Free Forever: {$updated}");

        return self::SUCCESS;
    }
}

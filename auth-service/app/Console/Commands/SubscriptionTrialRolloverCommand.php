<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 4 - Post-Trial 14-Day Free Forever Rollover Command
 */

namespace App\Console\Commands;

use App\Models\Organization\Tenant;
use Illuminate\Console\Command;

class SubscriptionTrialRolloverCommand extends Command
{
    protected $signature = 'subscription:trial-rollover';

    protected $description = 'Gracefully transition expired 14-day trial tenants to Free Forever tier without locking accounts.';

    public function handle(): int
    {
        $updated = Tenant::query()
            ->where('status', 'trial')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<', now())
            ->update([
                'status' => 'active',
                'client_tier' => 'free_personal',
                'updated_at' => now(),
            ]);

        $this->info("Trial rollover completed. Transitioned to Free Forever: {$updated}");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Auth\SessionIpHistory;
use App\Support\SchemaGuard;
use Illuminate\Console\Command;

class PruneSessionIpHistoryCommand extends Command
{
    protected $signature = 'sessions:prune-ip-history
                            {--days= : Retention window in days (default: 90)}';

    protected $description = 'Prune session IP history records older than the configured retention period.';

    public function handle(): int
    {
        if (! SchemaGuard::hasTable('session_ip_histories')) {
            $this->warn('Table session_ip_histories does not exist.');

            return self::SUCCESS;
        }

        $days = (int) ($this->option('days') ?: config('session.ip_history_retention_days', 90));
        $days = max(1, $days);

        $deleted = SessionIpHistory::olderThan($days)->delete();

        $this->info("Pruned {$deleted} session IP history rows older than {$days} days.");

        return self::SUCCESS;
    }
}

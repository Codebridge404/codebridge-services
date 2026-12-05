<?php

namespace App\Console\Commands;

use App\Services\SharedSecurityStateService;
use Illuminate\Console\Command;

class ReconcileSecurityStateOutbox extends Command
{
    protected $signature = 'security:reconcile-outbox {--limit=100}';

    protected $description = 'Retry pending transactional security state outbox events to shared Redis';

    public function handle(): int
    {
        $result = SharedSecurityStateService::reconcilePendingOutbox((int) $this->option('limit'));
        $this->info("Processed={$result['processed']} Dispatched={$result['dispatched']} Failed={$result['failed']}");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\Privacy\HistoryPruner;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Applies the retention periods in config('agents.retention'). Scheduled daily as `agents-prune-history`; while the host
 * runs essential cron only (config/dot_cron.php) it is skipped there until the owner allows it.
 */
class PruneAgentHistory extends Command
{
    protected $signature = 'agents:prune-history';

    protected $description = 'Erase and then delete finished agent runs, workflow executions and failed jobs past their retention';

    public function handle(HistoryPruner $pruner): int
    {
        $done = TenantContext::system(fn () => $pruner->prune());

        $this->info("Erased the content of {$done['runs_erased']} run(s); deleted {$done['runs_deleted']} run(s), {$done['workflows_deleted']} workflow execution(s) and {$done['failed_jobs_deleted']} failed job(s).");

        return self::SUCCESS;
    }
}

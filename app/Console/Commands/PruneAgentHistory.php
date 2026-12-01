<?php

namespace App\Console\Commands;

use App\Services\Privacy\HistoryPruner;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Applies the retention periods in config('agents.retention'). Scheduled daily as `agents-prune-history`, one of the
 * engine jobs in config/dot_cron.php: while the host runs essential cron only it is skipped unless DOT_CRON_ENGINE=true.
 */
class PruneAgentHistory extends Command
{
    protected $signature = 'agents:prune-history';

    protected $description = 'Erase and then delete finished agent runs, workflow executions, quiet chats and failed jobs past their retention';

    public function handle(HistoryPruner $pruner): int
    {
        $done = TenantContext::system(fn () => $pruner->prune());

        $this->info("Erased the content of {$done['runs_erased']} run(s); deleted {$done['runs_deleted']} run(s), {$done['workflows_deleted']} workflow execution(s), {$done['chats_deleted']} chat(s) and {$done['failed_jobs_deleted']} failed job(s).");

        return self::SUCCESS;
    }
}

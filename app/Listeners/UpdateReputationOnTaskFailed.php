<?php

namespace App\Listeners;

use App\Events\AgentTaskFailed;
use App\Services\AI\AgentReputationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Invalidates the agent reputation cache on task failure so failure_rate
 * is reflected immediately in subsequent reputation computes.
 */
class UpdateReputationOnTaskFailed implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'agents';

    public int $tries = 3;

    public function __construct(
        private readonly AgentReputationService $reputationService,
    ) {}

    public function handle(AgentTaskFailed $event): void
    {
        $task = $event->task;
        $deployment = $task->deployment;

        if (! $deployment) {
            return;
        }

        // Invalidate cached reputation to reflect increased failure rate
        $this->reputationService->invalidate(
            deploymentId: $deployment->id,
            organizationId: $task->organization_id,
        );
        // The people who look after the agent hear about the failure from RunAlerts (de-duplicated), not once per task here.
    }

    public function failed(AgentTaskFailed $event, Throwable $exception): void
    {
        Log::warning('[UpdateReputationOnTaskFailed] Failed', [
            'task_id' => $event->task->id,
            'error' => $exception->getMessage(),
        ]);
    }
}

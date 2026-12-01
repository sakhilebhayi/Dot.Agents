<?php

namespace App\Services\Triggers;

use App\Jobs\FireBusinessEvent;
use App\Models\AgentRun;
use App\Models\WorkflowExecution;

/**
 * Something happened that a business may have set work to follow.
 *
 * The loop rule (depth 1): work started by an event never raises another event. That covers a run an event trigger
 * started, a workflow an event trigger started, every step run of that workflow, and every agent those runs delegate
 * to. So an event trigger on workflow.finished or run.failed that points back at its own work fires once, never again.
 */
class BusinessEvents
{
    /** How far up a chain of delegations to look for the event that started it. */
    private const MAX_CHAIN = 10;

    public function raise(int $organizationId, string $event, string $key, string $summary): void
    {
        FireBusinessEvent::dispatch($organizationId, $event, $key, $summary);
    }

    public function runEnded(AgentRun $run): void
    {
        if ($run->status === AgentRun::FAILED && ! $run->is_test && ! $this->startedByEvent($run)) {
            $this->raise($run->organization_id, 'run.failed', $run->uuid, "{$run->deployment?->name} failed: {$run->error_message}");
        }
    }

    public function workflowEnded(WorkflowExecution $execution, string $status): void
    {
        if ($execution->origin !== WorkflowExecution::ORIGIN_EVENT) {
            $this->raise($execution->organization_id, 'workflow.finished', $execution->uuid, "{$execution->workflow?->name} ended as {$status}.");
        }
    }

    public function startedByEvent(AgentRun $run): bool
    {
        for ($depth = 0; $run !== null && $depth < self::MAX_CHAIN; $depth++) {
            if ($run->trigger_type === 'event') {
                return true;
            }

            if ($run->workflow_execution_id !== null
                && WorkflowExecution::forOrganization($run->organization_id)->whereKey($run->workflow_execution_id)->value('origin') === WorkflowExecution::ORIGIN_EVENT) {
                return true;
            }

            $run = $run->parent_run_id === null ? null : AgentRun::forOrganization($run->organization_id)->find($run->parent_run_id);
        }

        return false;
    }
}

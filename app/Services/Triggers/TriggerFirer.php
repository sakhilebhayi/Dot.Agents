<?php

namespace App\Services\Triggers;

use App\Actions\Agents\StartRunAction;
use App\Actions\Workflows\StartWorkflowAction;
use App\DTOs\Agents\StartRunData;
use App\DTOs\Workflows\StartWorkflowData;
use App\Exceptions\RunRefused;
use App\Models\AgentDeployment;
use App\Models\AgentRun;
use App\Models\AgentTrigger;
use App\Models\AgentWorkflow;
use App\Models\WorkflowExecution;
use App\Services\Runs\RunAlerts;
use App\Support\MarkedData;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Turns a trigger into work. Every fire has a key, so a repeated event or a retried delivery starts nothing twice. */
class TriggerFirer
{
    public function __construct(private readonly StartRunAction $runs, private readonly StartWorkflowAction $workflows, private readonly RunAlerts $alerts) {}

    public function fire(AgentTrigger $trigger, string $key, ?string $content = null): AgentRun|WorkflowExecution|null
    {
        $request = $this->wording($trigger, $content);
        $idempotency = "trigger:{$trigger->id}:{$key}";

        try {
            $work = $trigger->target_type === AgentTrigger::WORKFLOW
                ? $this->workflows->execute(AgentWorkflow::findOrFail($trigger->target_id), new StartWorkflowData($request, idempotencyKey: $idempotency, origin: $trigger->kind))
                : $this->runs->execute(AgentDeployment::findOrFail($trigger->target_id), new StartRunData(
                    $request, $trigger->kind, $trigger->uuid, $trigger->created_by, idempotencyKey: $idempotency,
                ));
        } catch (RunRefused|ValidationException|HttpException $e) {
            $trigger->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);
            rescue(fn () => $this->alerts->triggerFailed($trigger, mb_substr($e->getMessage(), 0, 500)));

            return null;
        }

        // Counted in the database, so two fires at once both count.
        $trigger->increment('run_count', 1, ['last_run_at' => now(), 'last_error' => null]);

        return $work;
    }

    private function wording(AgentTrigger $trigger, ?string $content): string
    {
        $instruction = trim((string) $trigger->instruction) ?: "Carry out your work for the trigger \"{$trigger->name}\".";

        return $content === null ? $instruction : $instruction."\n\nWhat arrived:\n".MarkedData::wrap('trigger', $content);
    }
}

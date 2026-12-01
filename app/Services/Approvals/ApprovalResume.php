<?php

namespace App\Services\Approvals;

use App\Jobs\AdvanceWorkflow;
use App\Jobs\RunAgentStep;
use App\Models\AgentApproval;
use App\Models\AgentEffect;
use App\Models\AgentRun;
use App\Models\AgentRunStep;
use App\Models\WorkflowStep;
use App\Services\Runs\Journal;
use App\Services\Runs\RunKick;
use App\Services\Runs\ToolJournal;
use Illuminate\Support\Facades\DB;

/** Puts a run back to work once a person has answered. Waiting held no process, so this is just the next step. */
class ApprovalResume
{
    public function __construct(
        private readonly Journal $journal,
        private readonly ToolJournal $toolJournal,
        private readonly RunKick $kick,
    ) {}

    /** @param  array<string, mixed>|null  $editedArguments */
    public function approved(AgentApproval $approval, ?array $editedArguments = null): void
    {
        $effect = $this->effect($approval);

        $effect?->update(['status' => AgentEffect::APPROVED, 'arguments' => $editedArguments ?? $effect->arguments]);
        $this->answerStep($approval, WorkflowStep::COMPLETED, null);

        $this->resume($approval, $editedArguments === null ? 'A person approved this' : 'A person changed this and approved it');
    }

    /** The model hears the person's own words, and the action is finished with. */
    public function declined(AgentApproval $approval, string $code, string $message): void
    {
        $effect = $this->effect($approval);
        $this->answerStep($approval, WorkflowStep::FAILED, $message);

        if ($effect !== null) {
            // The refusal and the journal line the model reads it from land together.
            DB::transaction(function () use ($approval, $effect, $code, $message) {
                $effect->update(['status' => AgentEffect::DENIED, 'error_code' => $code, 'error_message' => $message]);
                $this->toolJournal->result($approval->run, $effect, 'A person answered', $message, ['error' => true, 'code' => $code]);
            });
        }

        $this->resume($approval, 'A person answered');
    }

    /**
     * The answer is on record but the run never heard it: whatever came after the claim threw, or the worker died. Used by
     * RunSweeper. Carries on from the record: an approval is replayed (ApprovalDesk still checks the action against the
     * approved hash before anything runs, so an edit that was lost cannot run as the original); a refusal that already
     * reached the journal only wakes the run, otherwise it is told now.
     */
    public function recover(AgentApproval $approval): void
    {
        $effect = $this->effect($approval);

        if ($approval->status === 'approved') {
            $this->approved($approval);

            return;
        }

        if ($effect?->status === AgentEffect::DENIED) {
            $this->resume($approval, 'A person answered');

            return;
        }

        $this->declined($approval, (string) $approval->status, match ($approval->status) {
            'expired' => 'Nobody answered in time, so this was not done.',
            'rejected' => 'A person said no.',
            default => 'A person asked for changes.',
        });
    }

    /** An approval step in a workflow passes on what it was shown, and the workflow moves on. */
    private function answerStep(AgentApproval $approval, string $status, ?string $message): void
    {
        $step = $approval->workflow_step_id === null ? null : WorkflowStep::find($approval->workflow_step_id);

        if ($step === null) {
            return;
        }

        $step->update(['status' => $status, 'error_message' => $message, 'output' => $message === null ? implode("\n\n", (array) $approval->proposed_action['values']) : null, 'finished_at' => now()]);

        AdvanceWorkflow::dispatch($step->workflow_execution_id, $step->organization_id);
    }

    private function resume(AgentApproval $approval, string $title): void
    {
        $run = $approval->run;

        if ($run === null || $run->isFinished()) {
            return;
        }

        DB::transaction(function () use ($run, $approval, $title) {
            $this->journal->write($run, AgentRunStep::APPROVAL, $title, [
                'latency_ms' => (int) $approval->created_at->diffInMilliseconds(now()),
                'payload' => ['approval' => $approval->uuid],
            ]);

            $run->update(['status' => AgentRun::RUNNING]);
        });

        RunAgentStep::dispatch($run->id, $run->organization_id);
        $this->kick->after($run);
    }

    private function effect(AgentApproval $approval): ?AgentEffect
    {
        return $approval->agent_effect_id === null ? null : AgentEffect::find($approval->agent_effect_id);
    }
}

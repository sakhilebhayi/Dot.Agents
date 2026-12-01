<?php

namespace App\Services\Privacy;

use App\Models\AgentApproval;
use App\Models\AgentApprovalEvent;
use App\Models\AgentEffect;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\AgentRunStep;
use App\Models\AgentSession;
use App\Models\AgentTask;
use App\Models\AgentTrigger;
use App\Models\User;
use App\Models\WorkflowExecution;
use App\Models\WorkflowStep;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Removes the words from the record of work while keeping its shape: who ran what, when, how many steps and what it
 * cost. Used when a person asks for erasure (everything they wrote, or that was produced in their own chats and runs)
 * and by retention (the content of old finished runs).
 *
 * Work goes in short chunks, each its own transaction, so SQLite's single writer is never held for long. Every chunk can
 * be run again, so a failure part-way is finished by trying again.
 */
final class RunContentEraser
{
    private const CHUNK = 200;

    /** Run trigger types that a trigger, not a person, starts. */
    private const TRIGGER_FIRED = [AgentTrigger::SCHEDULE, AgentTrigger::WEBHOOK, AgentTrigger::EVENT];

    /**
     * Erase what a person wrote and what their own chats and runs produced. Their audit trail stays: it is hash-chained
     * and records that the erasure happened.
     *
     * @return array{runs: int, messages: int, notes: int, workflows: int}
     */
    public function forUser(User $user): array
    {
        $sessionIds = AgentSession::withoutGlobalScopes()->where('user_id', $user->id)->pluck('id')->all();

        // A run a trigger fired (schedule, webhook, event) carries the trigger's creator as initiated_by and the trigger in
        // trigger_ref: that is not the person's own work, so it is not theirs to erase. Runs in their chats always are.
        $runIds = AgentRun::withoutGlobalScopes()
            ->where(fn ($query) => $query->where(fn ($own) => $own->where('initiated_by', $user->id)->where('trigger_type', '!=', 'delegation')
                ->where(fn ($person) => $person->whereNotIn('trigger_type', self::TRIGGER_FIRED)->orWhereNull('trigger_ref')))
                ->orWhereIn('agent_session_id', $sessionIds))
            ->pluck('id')->all();
        $runIds = $this->withDelegations($runIds);

        // Work still under way for this person is stopped, so nothing new is written into what was just erased.
        AgentRun::withoutGlobalScopes()->whereIn('id', $runIds)->whereIn('status', AgentRun::OPEN)->whereNull('cancel_requested_at')
            ->toBase()->update(['cancel_requested_at' => now()]);

        $messages = 0;
        foreach (array_chunk($sessionIds, self::CHUNK) as $chunk) {
            $messages += DB::transaction(function () use ($chunk) {
                AgentSession::withoutGlobalScopes()->whereIn('id', $chunk)->toBase()
                    ->update(['title' => null, 'context' => null, 'metadata' => null, 'message_count' => 0]);

                return AgentMessage::withoutGlobalScopes()->whereIn('session_id', $chunk)->toBase()->delete();
            });
        }

        DB::transaction(fn () => $this->tasks(AgentTask::withoutGlobalScopes()->where('assigned_by', $user->id)));

        $notes = DB::transaction(function () use ($user) {
            AgentApproval::withoutGlobalScopes()->where('reviewed_by', $user->id)->toBase()
                ->update(['reviewer_notes' => null, 'reviewer_data' => null]);

            return AgentApprovalEvent::eraseNotesBy($user->id);
        });

        $workflowIds = WorkflowExecution::withoutGlobalScopes()->where('triggered_by', $user->id)->pluck('id')->all();

        return [
            'runs' => $this->runs($runIds),
            'messages' => $messages,
            'notes' => $notes,
            'workflows' => $this->workflows($workflowIds),
        ];
    }

    /**
     * Erase the words of the given runs: what was asked and answered, every journal payload, and what each tool was
     * given and returned. Returns how many runs were erased.
     *
     * @param  list<int>  $runIds
     */
    public function runs(array $runIds): int
    {
        $marker = Crypt::encryptString(AgentRun::ERASED);
        $erasedArguments = Crypt::encryptString((string) json_encode(['erased' => true]));

        foreach (array_chunk($runIds, self::CHUNK) as $chunk) {
            DB::transaction(function () use ($chunk, $marker, $erasedArguments) {
                AgentRun::withoutGlobalScopes()->whereIn('id', $chunk)->toBase()->update([
                    'input' => $marker,
                    'output' => $marker,
                    'summary' => AgentRun::ERASED,
                    'error_message' => null,
                    'content_erased_at' => now(),
                ]);

                AgentRunStep::erasePayloadsOf($chunk);

                AgentEffect::withoutGlobalScopes()->whereIn('agent_run_id', $chunk)->toBase()
                    ->update(['arguments' => $erasedArguments, 'result' => null, 'error_message' => null]);

                AgentApproval::withoutGlobalScopes()->whereIn('agent_run_id', $chunk)->toBase()
                    ->update(['description' => AgentRun::ERASED, 'proposed_action' => null, 'reviewer_notes' => null]);

                $this->tasks(AgentTask::withoutGlobalScopes()->whereIn('id', AgentRun::withoutGlobalScopes()->whereIn('id', $chunk)->select('agent_task_id')));
            });
        }

        return count($runIds);
    }

    /**
     * Work a person's run handed to teammates is part of it; a teammate's run started from someone else's work is not.
     *
     * @param  list<int>  $runIds
     * @return list<int>
     */
    private function withDelegations(array $runIds): array
    {
        $all = $runIds;

        for ($depth = 0, $parents = $runIds; $parents !== [] && $depth < 10; $depth++) {
            $parents = array_values(array_diff(AgentRun::withoutGlobalScopes()->where('trigger_type', 'delegation')->whereIn('parent_run_id', $parents)->pluck('id')->all(), $all));
            $all = [...$all, ...$parents];
        }

        return $all;
    }

    /** @param  Builder<AgentTask>  $tasks */
    private function tasks(Builder $tasks): void
    {
        $tasks->toBase()->update(['description' => AgentRun::ERASED, 'input_data' => null, 'output_data' => null, 'result_summary' => null]);
    }

    /**
     * Erase what went into and came out of the given workflow executions and their steps.
     *
     * @param  list<int>  $executionIds
     */
    public function workflows(array $executionIds): int
    {
        $marker = Crypt::encryptString(AgentRun::ERASED);

        foreach (array_chunk($executionIds, self::CHUNK) as $chunk) {
            DB::transaction(function () use ($chunk, $marker) {
                WorkflowExecution::withoutGlobalScopes()->whereIn('id', $chunk)->toBase()
                    ->update(['input_data' => null, 'output_data' => null, 'step_results' => null, 'error_message' => null]);

                WorkflowStep::withoutGlobalScopes()->whereIn('workflow_execution_id', $chunk)->toBase()
                    ->update(['input' => $marker, 'output' => $marker]);
            });
        }

        return count($executionIds);
    }
}

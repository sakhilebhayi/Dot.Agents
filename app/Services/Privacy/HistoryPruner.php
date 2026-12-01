<?php

namespace App\Services\Privacy;

use App\Models\AgentEffect;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\AgentRunStep;
use App\Models\AgentSession;
use App\Models\AgentUsageEvent;
use App\Models\WorkflowExecution;
use App\Models\WorkflowStep;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the record of work only as long as config('agents.retention') says. Every pass works in chunks, each its own
 * short transaction, so SQLite's single writer is never held for long, and a pass cut short is finished by the next.
 * Work that is still under way is never touched.
 */
final class HistoryPruner
{
    public function __construct(private readonly RunContentEraser $eraser) {}

    /** @return array{runs_erased: int, runs_deleted: int, workflows_deleted: int, failed_jobs_deleted: int, chats_deleted: int} */
    public function prune(): array
    {
        $days = config('agents.retention');

        return [
            'runs_erased' => $this->eraseOldRuns(now()->subDays((int) $days['runs_days'])),
            'runs_deleted' => $this->deleteOldRuns(now()->subDays(max((int) $days['runs_days'], (int) $days['usage_events_days']))),
            'workflows_deleted' => $this->deleteOldWorkflows(now()->subDays((int) $days['workflow_executions_days'])),
            'failed_jobs_deleted' => DB::table('failed_jobs')->where('failed_at', '<', now()->subDays((int) $days['failed_jobs_days']))->delete(),
            'chats_deleted' => $this->deleteQuietChats(now()->subDays((int) ($days['chat_days'] ?? 365))),
        ];
    }

    private function eraseOldRuns(Carbon $cutoff): int
    {
        $erased = 0;

        while (($ids = $this->finishedRuns($cutoff)->whereNull('content_erased_at')->limit($this->chunk())->pluck('id')->all()) !== []) {
            $erased += $this->eraser->runs($ids);
        }

        return $erased;
    }

    /** A run goes with everything that hangs off it: journal, effects and cost lines (approvals follow by cascade). */
    private function deleteOldRuns(Carbon $cutoff): int
    {
        $deleted = 0;

        while (($ids = $this->finishedRuns($cutoff)->limit($this->chunk())->pluck('id')->all()) !== []) {
            $deleted += DB::transaction(function () use ($ids) {
                AgentRunStep::purgeOf($ids);
                AgentEffect::withoutGlobalScopes()->whereIn('agent_run_id', $ids)->toBase()->delete();
                AgentUsageEvent::withoutGlobalScopes()->whereIn('agent_run_id', $ids)->toBase()->delete();

                return AgentRun::withoutGlobalScopes()->whereIn('id', $ids)->toBase()->delete();
            });
        }

        return $deleted;
    }

    /** A chat goes, with its messages, once nothing has been said in it since the cutoff. */
    private function deleteQuietChats(Carbon $cutoff): int
    {
        $deleted = 0;

        while (($ids = AgentSession::withoutGlobalScopes()->where('updated_at', '<', $cutoff)
            ->whereNotExists(fn ($recent) => $recent->selectRaw('1')->from('agent_messages')->whereColumn('agent_messages.session_id', 'agent_sessions.id')->where('agent_messages.created_at', '>=', $cutoff))
            ->orderBy('id')->limit($this->chunk())->pluck('id')->all()) !== []) {
            $deleted += DB::transaction(function () use ($ids) {
                AgentMessage::withoutGlobalScopes()->whereIn('session_id', $ids)->toBase()->delete();

                return AgentSession::withoutGlobalScopes()->whereIn('id', $ids)->toBase()->delete();
            });
        }

        return $deleted;
    }

    private function deleteOldWorkflows(Carbon $cutoff): int
    {
        $deleted = 0;

        while (($ids = $this->finishedWorkflows($cutoff)->limit($this->chunk())->pluck('id')->all()) !== []) {
            $deleted += DB::transaction(function () use ($ids) {
                WorkflowStep::withoutGlobalScopes()->whereIn('workflow_execution_id', $ids)->toBase()->delete();

                return WorkflowExecution::withoutGlobalScopes()->whereIn('id', $ids)->toBase()->delete();
            });
        }

        return $deleted;
    }

    /**
     * Finished runs whose last change is older than the cutoff, except the ones an agent test points at: those are the
     * evidence a version passed, and go with the test.
     *
     * @return Builder<AgentRun>
     */
    private function finishedRuns(Carbon $cutoff): Builder
    {
        return AgentRun::withoutGlobalScopes()
            ->whereIn('status', AgentRun::FINISHED)
            ->where(fn ($query) => $query->where('finished_at', '<', $cutoff)->orWhere(fn ($never) => $never->whereNull('finished_at')->where('updated_at', '<', $cutoff)))
            ->whereNotExists(fn ($test) => $test->selectRaw('1')->from('agent_test_results')->whereColumn('agent_test_results.agent_run_id', 'agent_runs.id'))
            ->orderBy('id');
    }

    /** @return Builder<WorkflowExecution> */
    private function finishedWorkflows(Carbon $cutoff): Builder
    {
        return WorkflowExecution::withoutGlobalScopes()
            ->whereNotIn('status', WorkflowExecution::OPEN)
            ->where(fn ($query) => $query->where('completed_at', '<', $cutoff)->orWhere(fn ($never) => $never->whereNull('completed_at')->where('updated_at', '<', $cutoff)))
            ->orderBy('id');
    }

    private function chunk(): int
    {
        return max(1, (int) config('agents.retention.chunk', 200));
    }
}

<?php

namespace App\Services\Runs;

use App\Jobs\AdvanceWorkflow;
use App\Jobs\RunAgentStep;
use App\Models\AgentApproval;
use App\Models\AgentEffect;
use App\Models\AgentRun;
use App\Models\WorkflowExecution;
use App\Services\Approvals\ApprovalResume;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Recovers what a dead worker left behind. Runs whose lease lapsed go back on the queue, from the journal. An effect
 * caught mid-call is marked unknown rather than repeated, because nobody can say whether it happened. A supervisor left
 * waiting on a teammate that has already finished hears the result, and a run whose approval was answered but never
 * resumed carries on. Each pass touches at most LIMIT rows of each kind,
 * because it also runs from the always-on queue heartbeat (SweepStuckRuns) on a shared host.
 */
class RunSweeper
{
    private const LIMIT = 100;

    /** Approval answers a run can carry on from. */
    private const ANSWERS = ['approved', 'rejected', 'changes_requested', 'expired'];

    /** An answered approval is left alone this long, so a person's own answer finishes resuming the run first. */
    private const ANSWER_GRACE_MINUTES = 5;

    public function __construct(private readonly DelegationReturn $delegation, private readonly ApprovalResume $approvals) {}

    /** @return array{resumed: int, unknown: int, returned: int, answered: int} */
    public function sweep(): array
    {
        $unknown = AgentEffect::query()
            ->where('status', AgentEffect::EXECUTING)
            ->where('updated_at', '<', now()->subSeconds((int) config('agents.stale_seconds')))
            ->update(['status' => AgentEffect::UNKNOWN, 'error_code' => 'outcome_unknown', 'error_message' => 'The worker stopped during this call, so whether it happened is unknown.']);

        $resumed = 0;

        AgentRun::query()
            ->whereIn('status', [AgentRun::QUEUED, AgentRun::RUNNING])
            ->where(fn ($query) => $query->whereNull('leased_until')->orWhere('leased_until', '<', now()))
            ->where('updated_at', '<', now()->subSeconds((int) config('agents.stale_seconds')))
            ->orderBy('id')->limit(self::LIMIT)->get()
            ->each(function (AgentRun $run) use (&$resumed) {
                if ($this->alreadyQueued($run)) {
                    return;
                }

                $run->touch();
                RunAgentStep::dispatch($run->id, $run->organization_id);
                $resumed++;
            });

        $returned = $this->returnFinishedTeammates();
        $answered = $this->resumeAnsweredApprovals();

        WorkflowExecution::whereIn('status', WorkflowExecution::OPEN)
            ->where('updated_at', '<', now()->subSeconds((int) config('agents.stale_seconds')))
            ->orderBy('id')->limit(self::LIMIT)->get()
            ->each(function (WorkflowExecution $execution) {
                $execution->touch();
                AdvanceWorkflow::dispatch($execution->id, $execution->organization_id);
            });

        return compact('resumed', 'unknown', 'returned', 'answered');
    }

    /**
     * A teammate that finished while its supervisor was still settling into WAITING_AGENT (or whose report back was
     * lost with a worker) leaves the effect waiting and nobody to wake the supervisor. DelegationReturn claims the
     * effect, so running this alongside the normal path reports back once.
     */
    private function returnFinishedTeammates(): int
    {
        $children = AgentRun::whereIn('status', AgentRun::FINISHED)
            ->whereIn('id', AgentEffect::where('status', AgentEffect::WAITING)->whereNotNull('child_run_id')->select('child_run_id'))
            ->orderBy('id')->limit(self::LIMIT)->get();

        $returned = 0;

        foreach ($children as $child) {
            $returned += $this->delegation->back($child) ? 1 : 0;
        }

        // Every teammate has answered, but the wake-up was lost with a worker.
        AgentRun::where('status', AgentRun::WAITING_AGENT)
            ->where('updated_at', '<', now()->subSeconds((int) config('agents.stale_seconds')))
            ->whereDoesntHave('effects', fn ($query) => $query->where('status', AgentEffect::WAITING))
            ->orderBy('id')->limit(self::LIMIT)->get()
            ->each(function (AgentRun $run) use (&$returned) {
                $returned += $this->delegation->wake($run) ? 1 : 0;
            });

        return $returned;
    }

    /**
     * A person answered and the claim committed, but resuming the run threw (or the worker died) before the run left
     * WAITING_APPROVAL. Nothing would ever wake it. Only runs with no approval still open, whose answer is a few minutes
     * old, are picked up, so this never races the request that is answering.
     */
    private function resumeAnsweredApprovals(): int
    {
        $before = now()->subMinutes(self::ANSWER_GRACE_MINUTES);
        $answered = 0;

        AgentRun::where('status', AgentRun::WAITING_APPROVAL)
            ->where('updated_at', '<', $before)
            ->whereNotExists(fn ($query) => $query->from('agent_approvals')->whereColumn('agent_approvals.agent_run_id', 'agent_runs.id')->where('agent_approvals.status', 'pending'))
            ->whereExists(fn ($query) => $query->from('agent_approvals')->whereColumn('agent_approvals.agent_run_id', 'agent_runs.id')->whereIn('agent_approvals.status', self::ANSWERS)->where('agent_approvals.updated_at', '<', $before))
            ->orderBy('id')->limit(self::LIMIT)->get()
            ->each(function (AgentRun $run) use (&$answered) {
                $approval = AgentApproval::where('agent_run_id', $run->id)->whereIn('status', self::ANSWERS)->latest('id')->first();

                try {
                    $this->approvals->recover($approval);
                    $answered++;
                } catch (Throwable $e) {
                    report($e); // one run that still cannot resume does not stop the rest of the sweep
                }
            });

        return $answered;
    }

    private function alreadyQueued(AgentRun $run): bool
    {
        if (config('agents.queue_connection') === 'sync') {
            return false;
        }

        // The payload is JSON holding the serialized job, so its quotes are escaped. Narrow with plain fragments, then
        // read the few candidates' command and match the job class and run id exactly.
        $connection = config('queue.connections.agents');

        return DB::connection($connection['connection'] ?? null)->table((string) $connection['table'])
            ->where('queue', config('agents.queue'))
            ->where('payload', 'like', '%RunAgentStep%')
            ->where('payload', 'like', '%i:'.$run->id.';%')
            ->limit(50)->pluck('payload')
            ->contains(function (string $payload) use ($run) {
                $data = json_decode($payload, true)['data'] ?? [];

                return ($data['commandName'] ?? null) === RunAgentStep::class
                    && str_contains((string) ($data['command'] ?? ''), '"runId";i:'.$run->id.';');
            });
    }
}

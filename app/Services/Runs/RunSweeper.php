<?php

namespace App\Services\Runs;

use App\Jobs\AdvanceWorkflow;
use App\Jobs\RunAgentStep;
use App\Models\AgentEffect;
use App\Models\AgentRun;
use App\Models\WorkflowExecution;
use Illuminate\Support\Facades\DB;

/**
 * Recovers what a dead worker left behind. Runs whose lease lapsed go back on the queue, from the journal. An effect
 * caught mid-call is marked unknown rather than repeated, because nobody can say whether it happened. A supervisor left
 * waiting on a teammate that has already finished hears the result. Each pass touches at most LIMIT rows of each kind,
 * because it also runs from the always-on queue heartbeat (SweepStuckRuns) on a shared host.
 */
class RunSweeper
{
    private const LIMIT = 100;

    public function __construct(private readonly DelegationReturn $delegation) {}

    /** @return array{resumed: int, unknown: int, returned: int} */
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

        WorkflowExecution::whereIn('status', WorkflowExecution::OPEN)
            ->where('updated_at', '<', now()->subSeconds((int) config('agents.stale_seconds')))
            ->orderBy('id')->limit(self::LIMIT)->get()
            ->each(function (WorkflowExecution $execution) {
                $execution->touch();
                AdvanceWorkflow::dispatch($execution->id, $execution->organization_id);
            });

        return compact('resumed', 'unknown', 'returned');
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

    private function alreadyQueued(AgentRun $run): bool
    {
        if (config('agents.queue_connection') === 'sync') {
            return false;
        }

        return DB::table((string) config('queue.connections.agents.table'))
            ->where('queue', config('agents.queue'))
            ->where('payload', 'like', '%"runId";i:'.$run->id.';%')
            ->exists();
    }
}

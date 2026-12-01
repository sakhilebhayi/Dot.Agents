<?php

namespace App\Services\Runs;

use App\Jobs\RunAgentStep;
use App\Models\AgentEffect;
use App\Models\AgentRun;
use App\Support\MarkedData;
use Illuminate\Support\Facades\DB;

/**
 * When a teammate finishes, its supervisor hears the result, and takes on whatever the teammate was exposed to. The
 * teammate's finish, the supervisor's own step, and the sweeper can all get here, so the effect is claimed before it
 * is answered and the supervisor is woken by whichever of them moves it out of WAITING_AGENT: once, and never not.
 */
class DelegationReturn
{
    public function __construct(private readonly ToolJournal $journal) {}

    /** @return bool Whether this call was the one that reported back. */
    public function back(AgentRun $child): bool
    {
        $effect = AgentEffect::where('child_run_id', $child->id)->where('status', AgentEffect::WAITING)->first();
        $parent = AgentRun::find($child->parent_run_id);

        if ($effect === null || $parent === null) {
            return false;
        }

        $worked = $child->status === AgentRun::COMPLETED;
        $content = $worked ? MarkedData::wrap('teammate', (string) $child->output) : "Your teammate could not finish: {$child->error_message}";
        $status = $worked ? AgentEffect::DONE : AgentEffect::FAILED;

        // The answer and the journal line the model reads it from land together, or not at all.
        $claimed = DB::transaction(function () use ($effect, $parent, $child, $status, $content, $worked) {
            if (AgentEffect::whereKey($effect->id)->where('status', AgentEffect::WAITING)->update(['status' => $status]) !== 1) {
                return false;
            }

            $effect->forceFill(['status' => $status, 'result' => ['content' => $content]])->save();
            AgentRun::whereKey($parent->id)->update(['taint' => DB::raw('taint | '.(int) $child->taint)]);
            $this->journal->result($parent, $effect, 'A teammate reported back', $content, $worked ? [] : ['error' => true]);

            return true;
        });

        if ($claimed) {
            $this->wake($parent);
        }

        return $claimed;
    }

    /**
     * Moves a supervisor out of WAITING_AGENT once nothing is left waiting, and queues its next step. The conditional
     * update means only one caller ever wins, and a supervisor still holding its lease (it is in the middle of settling
     * into WAITING_AGENT) is left for RunStepper, which calls this again once it has let go.
     */
    public function wake(AgentRun $parent): bool
    {
        if (AgentEffect::where('agent_run_id', $parent->id)->where('status', AgentEffect::WAITING)->exists()) {
            return false;
        }

        $woken = AgentRun::whereKey($parent->id)
            ->where('status', AgentRun::WAITING_AGENT)
            ->where(fn ($query) => $query->whereNull('leased_until')->orWhere('leased_until', '<', now()))
            ->update(['status' => AgentRun::RUNNING, 'updated_at' => now()]) === 1;

        if ($woken) {
            RunAgentStep::dispatch($parent->id, $parent->organization_id);
        }

        return $woken;
    }
}

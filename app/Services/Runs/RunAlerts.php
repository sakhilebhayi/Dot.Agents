<?php

namespace App\Services\Runs;

use App\Models\AgentDeployment;
use App\Models\AgentRun;
use App\Models\AgentTrigger;
use App\Models\User;
use App\Notifications\AgentAlertNotification;
use App\Notifications\PlatformMessage;
use App\Services\Insights\BudgetWatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Tells the people who look after an agent when its work went wrong, without flooding them: at most one failure notice
 * per agent an hour, one "keeps failing" email per agent an hour, one trigger notice per trigger a day and one budget
 * stop per business a day. Test runs and stops a person chose (cancel, pause) say nothing. Email goes out only for the
 * budget stop and for repeated failures; everything else is the bell.
 */
class RunAlerts
{
    /** Stops a person caused or already knows about. */
    private const QUIET = ['cancelled', 'agent_stopped', 'business_suspended'];

    public function __construct(private readonly FailureCount $failures, private readonly BudgetWatch $budget) {}

    public function runStopped(AgentRun $run, string $status, string $code, string $message): void
    {
        if ($run->is_test || $status === AgentRun::CANCELLED || in_array($code, self::QUIET, true)) {
            return;
        }

        if ($code === 'business_budget') {
            $this->budgetStopped($run);

            return;
        }

        $deployment = $run->deployment;
        if ($deployment === null) {
            return;
        }

        $link = route('runs.show', ['run' => $run->uuid], false);
        $facts = ['Agent' => $deployment->name, 'What happened' => $message, 'Run' => Str::limit((string) $run->summary, 120)];

        if ($this->failures->isRepeated($deployment->id) && Cache::add("alerts:repeated:{$deployment->id}", true, 3600)) {
            $count = $this->failures->lastHour($deployment->id);
            $this->send("alerts:repeated:{$deployment->id}", $this->keepers($deployment), new PlatformMessage($run->organization_id, 'agent_failing', "{$deployment->name} keeps failing", "{$count} runs failed or stopped in the last hour. The latest: {$message}", 'high', $link, 'Open the latest run', ['run' => $run->uuid, 'code' => $code]), [
                'subject' => "{$deployment->name} has failed {$count} times in the last hour",
                'intro' => "{$deployment->name} failed or stopped {$count} times in the last hour. The agent is still switched on, so new work will keep reaching it until someone looks.",
                'facts' => $facts,
            ]);

            return;
        }

        if (Cache::add("alerts:run:{$deployment->id}", true, 3600)) {
            $this->send("alerts:run:{$deployment->id}", $this->keepers($deployment), new PlatformMessage($run->organization_id, 'run_failed', "{$deployment->name} could not finish a run", $message, 'warning', $link, 'Open the run', ['run' => $run->uuid, 'code' => $code]));
        }
    }

    public function triggerFailed(AgentTrigger $trigger, string $error): void
    {
        if (! Cache::add($key = "alerts:trigger:{$trigger->id}:".now()->format('Y-m-d'), true, 86400)) {
            return;
        }

        $deployment = $trigger->target_type === AgentTrigger::WORKFLOW ? null : AgentDeployment::withoutGlobalScope('organization')->find($trigger->target_id);
        $people = $deployment === null ? collect() : $this->keepers($deployment);
        $creator = $trigger->created_by === null ? null : $this->members($trigger->organization_id, [$trigger->created_by])->first();
        $link = $deployment === null ? route('workflows.index', absolute: false) : route('agents.show', ['deployment' => $deployment], false);

        $this->send($key, $people->push($creator)->filter()->unique('id'), new PlatformMessage($trigger->organization_id, 'trigger_failed', "The trigger \"{$trigger->name}\" could not start work", $error, 'warning', $link, 'Check the trigger', ['trigger' => $trigger->uuid]));
    }

    public function contractBreach(AgentDeployment $deployment, string $bound, float $measured, float $limit): void
    {
        if (! Cache::add($key = "alerts:breach:{$deployment->id}", true, 3600)) {
            return;
        }

        $what = $bound === 'wall_clock' ? sprintf('ran for %d seconds against a limit of %d', $measured, $limit) : sprintf('made %d tool calls against a limit of %d', $measured, $limit);

        $this->send($key, $this->keepers($deployment), new PlatformMessage($deployment->organization_id, 'run_contract_breach', "{$deployment->name} went past its run limits", "A run {$what}.", 'warning', route('agents.show', ['deployment' => $deployment], false), 'Open the agent', ['bound' => $bound]));
    }

    private function budgetStopped(AgentRun $run): void
    {
        if (! Cache::add($key = "alerts:budget:{$run->organization_id}:".now()->format('Y-m-d'), true, 86400)) {
            return;
        }

        $this->send($key, $this->budget->payers($run->organization_id), new PlatformMessage($run->organization_id, 'budget_stop', 'Agents stopped: the monthly budget is used up', 'Runs are stopping because this business reached the monthly budget it set for agents. Raise the budget or wait for next month.', 'high', route('usage', absolute: false), 'See usage and the budget'), [
            'subject' => 'Your agents have stopped: the monthly budget is used up',
            'intro' => 'This business has reached the monthly budget it set for agents, so runs stop before their next step. Nothing more is spent until the budget is raised or the month turns.',
            'facts' => ['Spent this month' => number_format($this->budget->spentThisMonth($run->organization_id), 2)],
            'tone' => 'hold',
        ]);
    }

    /** @return Collection<int, User> the agent's owner and the person who deployed it, while they are still in the business */
    private function keepers(AgentDeployment $deployment): Collection
    {
        return $this->members($deployment->organization_id, array_filter([$deployment->owner_id, $deployment->deployed_by]));
    }

    /** @param  list<int|string>  $ids @return Collection<int, User> */
    private function members(int $organizationId, array $ids): Collection
    {
        return $ids === [] ? collect() : User::whereKey($ids)->whereIn('id', DB::table('organization_user')->where('organization_id', $organizationId)->select('user_id'))->get();
    }

    /**
     * The throttle key was claimed before anyone was known to hear it; with nobody to tell it is released, so the next
     * alert can still go out once someone is there.
     *
     * @param  Collection<int, User>  $people  @param  array<string, mixed>|null  $email
     */
    private function send(string $throttle, Collection $people, PlatformMessage $message, ?array $email = null): void
    {
        if ($people->isEmpty()) {
            Cache::forget($throttle);

            return;
        }

        Notification::send($people, new AgentAlertNotification($message, $email));
    }
}

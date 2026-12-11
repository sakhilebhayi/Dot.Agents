<?php

namespace App\Console\Commands;

use App\Models\AgentApproval;
use App\Models\AgentDeployment;
use App\Models\AgentRun;
use App\Models\Organization;
use App\Models\User;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Digital office, O5: tells InfoDot, for each business linked to it, what its agents wait on, and the figures for its Dot.Agents card.
 * A business here is an Organization carrying the InfoDot company id; everything is read inside that business (TenantContext).
 *
 *   actions an agent asked to take that wait for a decision go to the person they were asked of,
 *   runs that failed in the last week, one item per agent with the count, go to the business's owners and admins.
 *
 * Only the agent's name, the risk and the dates are sent: never the action's wording, its arguments, a run's input, output or error,
 * which can carry business data or a customer's details. Each report is the business's whole current set ("complete"), so anything
 * decided or expired drops out on the next run. Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'agents:report-activity';

    protected $description = 'Send each linked business\'s waiting agent approvals and failed runs to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    /** A failed run is reported for this many days. */
    private const FAILED_DAYS = 7;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Organization::query()->whereNotNull('infodot_team_uuid')->orderBy('id')
            ->each(function (Organization $organization) use ($hub, &$sent, &$failed) {
                try {
                    [$items, $summary] = TenantContext::forOrganization($organization->id, fn () => [$this->items(), $this->summary()]);
                    $response = $hub->request()->post('/activity', [
                        'company' => $organization->infodot_team_uuid,
                        'items' => $items,
                        'complete' => true,
                        'summary' => $summary,
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the business no longer holds Dot.Agents on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The business's figures for its Dot.Agents card. A figure with nothing in it is still sent, so the card can say none.
     *
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(): array
    {
        $approvals = $this->waiting()->count();
        $failedRuns = $this->failedRuns()->count();
        $running = AgentRun::query()->whereIn('status', AgentRun::OPEN)->count();
        $agents = AgentDeployment::query()->where('status', 'active')->count();

        return [
            ['label' => 'Approvals waiting', 'count' => $approvals, 'tone' => $approvals > 0 ? 'attention' : 'normal', 'url' => route('governance.approvals')],
            ['label' => 'Failed runs this week', 'count' => $failedRuns, 'tone' => $failedRuns > 0 ? 'warning' : 'normal', 'url' => route('runs.index')],
            ['label' => 'Runs in progress', 'count' => $running, 'tone' => 'normal', 'url' => route('runs.index')],
            ['label' => 'Active agents', 'count' => $agents, 'tone' => 'normal', 'url' => route('dashboard')],
        ];
    }

    /** @return list<array<string, string>> */
    private function items(): array
    {
        $approvals = $this->waiting()->orderBy('created_at')->orderBy('id')->limit(self::LIMIT)->get();
        $failures = $this->failedRuns()->groupBy('agent_deployment_id')
            ->selectRaw('agent_deployment_id, count(*) as failed_count, max(finished_at) as latest')->orderBy('agent_deployment_id')->limit(self::LIMIT)->get();

        $agents = AgentDeployment::query()->whereIn('id', $approvals->pluck('agent_deployment_id')->merge($failures->pluck('agent_deployment_id'))->filter()->unique())
            ->pluck('name', 'id');
        $people = User::query()->whereIn('id', $approvals->pluck('requested_from')->filter()->unique())->whereNotNull('infodot_user_uuid')
            ->pluck('infodot_user_uuid', 'id');

        $items = $approvals->map(function (AgentApproval $approval) use ($agents, $people) {
            $asked = CarbonImmutable::instance($approval->created_at ?? now());
            $what = ucfirst((string) ($approval->risk_level ?: 'unrated')).' risk';
            if ($approval->expires_at !== null) {
                $what .= ', expires '.CarbonImmutable::instance($approval->expires_at)->format('j M H:i');
            }

            return $this->item('approval-'.$approval->id, 'Approve an action by '.($agents->get($approval->agent_deployment_id) ?? 'an agent'), $what, 'approval',
                'high', route('governance.approvals'), $asked, $people->get($approval->requested_from));
        });

        $items = $items->concat($failures->map(function (AgentRun $failure) use ($agents) {
            $count = (int) $failure->getAttribute('failed_count');
            $latest = CarbonImmutable::parse((string) $failure->getAttribute('latest'));

            return $this->item('failed-'.$failure->agent_deployment_id, $count.' failed '.($count === 1 ? 'run' : 'runs').': '.($agents->get($failure->agent_deployment_id) ?? 'an agent'),
                'Last on '.$latest->format('j M'), 'review', 'normal', route('runs.index'), $latest, null);
        }));

        return array_values($items->sortBy([['priority', 'asc'], ['at', 'asc']])->take(self::LIMIT)->all());
    }

    /** @return Builder<AgentApproval> */
    private function waiting()
    {
        return AgentApproval::query()->where('status', 'pending')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** @return Builder<AgentRun> */
    private function failedRuns()
    {
        return AgentRun::query()->where('status', AgentRun::FAILED)->where('is_test', false)
            ->where('finished_at', '>=', CarbonImmutable::now()->subDays(self::FAILED_DAYS));
    }

    /** @return array<string, string> */
    private function item(string $id, string $title, string $what, string $kind, string $priority, string $url, CarbonImmutable $at, ?string $person): array
    {
        return array_filter([
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'url' => $url,
            'at' => $at->toIso8601String(),
            'priority' => $priority,
            'audience' => $person !== null ? 'person' : 'approvers',
            'person' => $person,
        ], fn ($value) => $value !== null);
    }
}

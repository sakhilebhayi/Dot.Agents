<?php

namespace Tests\Feature;

use App\Models\AgentApproval;
use App\Models\AgentDeployment;
use App\Models\AgentRun;
use App\Models\Organization;
use App\Models\User;
use App\Support\EssentialCron;
use App\Support\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Digital office O5: each business linked to InfoDot gets one complete report of what its agents wait on (approvals, for the person
 * asked; runs that failed this week, per agent) with its card figures. The action's wording and a run's content are never sent.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '77777777-1111-4111-8111-111111111111';

    private const REVIEWER = '77777777-2222-4222-8222-222222222222';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'agents', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);
    }

    private function business(?string $uuid, string $name): Organization
    {
        return Organization::factory()->create(['name' => $name, 'owner_id' => User::factory()->create()->id, 'infodot_team_uuid' => $uuid]);
    }

    private function agent(Organization $organization, string $name): AgentDeployment
    {
        return AgentDeployment::factory()->create(['organization_id' => $organization->id, 'status' => 'active', 'enable_memory' => false, 'name' => $name]);
    }

    private function agentRun(AgentDeployment $agent, string $status, ?Carbon $finished = null): AgentRun
    {
        return AgentRun::create([
            'organization_id' => $agent->organization_id, 'agent_deployment_id' => $agent->id, 'config_version_id' => $agent->published_version_id, 'trigger_type' => 'manual',
            'status' => $status, 'summary' => 'Pay the secret supplier', 'input' => 'x', 'error_message' => 'secret account number', 'limits' => [],
            'started_at' => ($finished ?? now())->copy()->subMinute(), 'finished_at' => $finished,
        ]);
    }

    public function test_waiting_approvals_go_to_the_person_asked_and_failed_runs_to_the_business(): void
    {
        Carbon::setTestNow('2026-12-08 10:00');
        $reviewer = User::factory()->create(['infodot_user_uuid' => self::REVIEWER]);
        $acme = $this->business(self::COMPANY, 'Acme');
        $other = $this->business(null, 'Not linked');

        [$asked, $invoices] = TenantContext::system(function () use ($acme, $other, $reviewer) {
            $invoices = $this->agent($acme, 'Invoice checker');
            $writer = $this->agent($acme, 'Writer');
            $asked = AgentApproval::factory()->create(['organization_id' => $acme->id, 'agent_deployment_id' => $invoices->id, 'requested_from' => $reviewer->id,
                'title' => 'Email the secret price list', 'risk_level' => 'high', 'expires_at' => now()->addHours(24)]);
            AgentApproval::factory()->create(['organization_id' => $acme->id, 'agent_deployment_id' => $invoices->id, 'status' => 'approved']);
            AgentApproval::factory()->create(['organization_id' => $acme->id, 'agent_deployment_id' => $invoices->id, 'expires_at' => now()->subHour()]);
            $this->agentRun($invoices, AgentRun::FAILED, now()->subDay());
            $this->agentRun($invoices, AgentRun::FAILED, now()->subDays(2));
            $this->agentRun($invoices, AgentRun::FAILED, now()->subDays(9));
            $this->agentRun($writer, AgentRun::COMPLETED, now()->subHour());
            $this->agentRun($writer, AgentRun::RUNNING);
            $this->agentRun($this->agent($other, 'Theirs'), AgentRun::FAILED, now()->subHour());

            return [$asked, $invoices];
        });

        $this->artisan('agents:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports, 'Only the linked business is reported');
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true], [$report['company'], $report['complete']]);
        $this->assertSame(['approval-'.$asked->id, 'failed-'.$invoices->id], array_column($report['items'], 'id'), 'Not decided or expired approvals, nor another business');

        [$approval, $failures] = $report['items'];
        $this->assertSame(['Approve an action by Invoice checker', 'High risk, expires 9 Dec 10:00', 'approval', 'high', 'person', self::REVIEWER],
            [$approval['title'], $approval['what'], $approval['kind'], $approval['priority'], $approval['audience'], $approval['person']]);
        $this->assertSame(route('governance.approvals'), $approval['url']);
        $this->assertSame(['2 failed runs: Invoice checker', 'Last on 7 Dec', 'review', 'approvers'],
            [$failures['title'], $failures['what'], $failures['kind'], $failures['audience']]);
        $this->assertStringNotContainsString('secret', json_encode($report), 'No action wording or run content is sent');

        $this->assertSame(['Approvals waiting' => 1, 'Failed runs this week' => 2, 'Runs in progress' => 1, 'Active agents' => 2],
            collect($report['summary'])->pluck('count', 'label')->all());
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        $this->business(self::COMPANY, 'Acme');

        config(['dotconnect.enabled' => false]);
        $this->artisan('agents:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('agents:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_the_report_runs_hourly_and_keeps_running_under_essential_only_cron(): void
    {
        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => false]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $event = collect($schedule->events())->first(fn ($e) => $e->description === 'agents-report-activity');
        $this->assertNotNull($event, 'agents:report-activity is scheduled');
        $this->assertSame('37 * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app), 'It keeps running under essential-only, with the engine paused');
    }
}

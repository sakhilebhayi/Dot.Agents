<?php

namespace Tests\Feature\Console;

use App\Actions\Agents\StartRunAction;
use App\DTOs\Agents\StartRunData;
use App\Models\AgentDeployment;
use App\Models\AgentEffect;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\AgentRunStep;
use App\Models\AgentSession;
use App\Models\AgentUsageEvent;
use App\Models\AgentWorkflow;
use App\Models\WorkflowExecution;
use App\Models\WorkflowStep;
use App\Services\Runs\Journal;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** EA-2 D-05: the record of work is kept only as long as config('agents.retention') says. */
class PruneAgentHistoryTest extends TestCase
{
    use RefreshDatabase;

    private AgentDeployment $deployment;

    protected function setUp(): void
    {
        parent::setUp();

        config(['agents.retention' => ['runs_days' => 365, 'usage_events_days' => 400, 'workflow_executions_days' => 365, 'failed_jobs_days' => 30, 'chat_days' => 365, 'chunk' => 2]]);
        $this->deployment = AgentDeployment::factory()->create(['status' => 'active']);
    }

    private function runFinished(int $daysAgo, string $status = AgentRun::COMPLETED): AgentRun
    {
        $run = app(StartRunAction::class)->execute($this->deployment, new StartRunData("Run from {$daysAgo} days ago", deferred: true));
        $step = app(Journal::class)->write($run, AgentRunStep::MODEL, 'Wrote an answer', ['payload' => ['message' => ['role' => 'assistant', 'text' => 'Private answer']]]);
        AgentEffect::create([
            'organization_id' => $run->organization_id, 'agent_run_id' => $run->id, 'call_id' => 'c-'.$run->id, 'tool_key' => 'calculator',
            'idempotency_key' => 'k-'.$run->id, 'status' => AgentEffect::DONE, 'arguments' => ['sum' => '1+1'],
        ]);
        AgentUsageEvent::create([
            'organization_id' => $run->organization_id, 'agent_deployment_id' => $run->agent_deployment_id, 'agent_run_id' => $run->id,
            'agent_run_step_id' => $step->id, 'provider' => 'scripted', 'model' => 'scripted', 'cost' => 0.01, 'created_at' => now()->subDays($daysAgo),
        ]);
        $finished = in_array($status, AgentRun::FINISHED, true) ? now()->subDays($daysAgo) : null;
        $run->forceFill(['status' => $status, 'output' => 'Private answer', 'finished_at' => $finished])->save();
        AgentRun::whereKey($run->id)->toBase()->update(['updated_at' => now()->subDays($daysAgo), 'created_at' => now()->subDays($daysAgo)]);

        return $run->refresh();
    }

    public function test_a_run_past_the_content_period_loses_its_words_and_keeps_its_figures(): void
    {
        $run = $this->runFinished(370);

        $this->artisan('agents:prune-history')->assertSuccessful();

        $run->refresh();
        $this->assertSame(AgentRun::ERASED, $run->input);
        $this->assertNotNull($run->content_erased_at);
        $this->assertNull(AgentRunStep::where('agent_run_id', $run->id)->sole()->payload);
        $this->assertSame(1, AgentUsageEvent::where('agent_run_id', $run->id)->count());
    }

    public function test_a_run_past_both_periods_goes_with_its_steps_effects_and_cost_lines(): void
    {
        $runs = collect(range(1, 5))->map(fn () => $this->runFinished(410));
        $recent = $this->runFinished(10);

        $this->artisan('agents:prune-history')->assertSuccessful();

        $this->assertSame([$recent->id], AgentRun::pluck('id')->all());
        foreach ([AgentRunStep::class, AgentEffect::class, AgentUsageEvent::class] as $model) {
            $this->assertSame(0, $model::whereIn('agent_run_id', $runs->pluck('id'))->count(), $model);
        }
        $this->assertSame('Run from 10 days ago', $recent->fresh()->input);
        $this->assertSame(1, AgentRunStep::where('agent_run_id', $recent->id)->count());
    }

    public function test_a_run_still_under_way_is_never_touched_however_old(): void
    {
        $open = [$this->runFinished(900, AgentRun::RUNNING), $this->runFinished(900, AgentRun::WAITING_APPROVAL), $this->runFinished(900, AgentRun::QUEUED)];

        $this->artisan('agents:prune-history')->assertSuccessful();

        foreach ($open as $run) {
            $this->assertSame('Run from 900 days ago', $run->fresh()->input);
            $this->assertSame(1, AgentRunStep::where('agent_run_id', $run->id)->count());
        }
    }

    public function test_a_run_that_is_evidence_for_an_agent_test_stays(): void
    {
        $run = $this->runFinished(900);
        $case = DB::table('agent_test_cases')->insertGetId([
            'organization_id' => $run->organization_id, 'agent_deployment_id' => $run->agent_deployment_id, 'name' => 'Case', 'input' => 'Hi', 'checks' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('agent_test_results')->insert([
            'organization_id' => $run->organization_id, 'agent_test_case_id' => $case, 'config_version_id' => $run->config_version_id, 'agent_run_id' => $run->id, 'status' => 'passed', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('agents:prune-history')->assertSuccessful();

        $this->assertNotNull($run->fresh());
    }

    public function test_old_finished_workflow_executions_and_failed_jobs_go(): void
    {
        $workflow = AgentWorkflow::factory()->create(['organization_id' => $this->deployment->organization_id]);
        $old = WorkflowExecution::create(['workflow_id' => $workflow->id, 'organization_id' => $workflow->organization_id, 'status' => 'completed', 'completed_at' => now()->subDays(400), 'started_at' => now()->subDays(400)]);
        $waiting = WorkflowExecution::create(['workflow_id' => $workflow->id, 'organization_id' => $workflow->organization_id, 'status' => 'waiting_approval', 'started_at' => now()->subDays(400)]);
        WorkflowStep::create(['organization_id' => $old->organization_id, 'workflow_execution_id' => $old->id, 'node_uuid' => (string) Str::uuid(), 'label' => 'Step', 'kind' => 'agent', 'status' => 'completed', 'input' => 'x']);
        DB::table('failed_jobs')->insert([
            ['uuid' => (string) Str::uuid(), 'connection' => 'agents', 'queue' => 'q', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(31)],
            ['uuid' => (string) Str::uuid(), 'connection' => 'agents', 'queue' => 'q', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(2)],
        ]);

        $this->artisan('agents:prune-history')->assertSuccessful();

        $this->assertNull(WorkflowExecution::find($old->id));
        $this->assertSame(0, WorkflowStep::where('workflow_execution_id', $old->id)->count());
        $this->assertNotNull(WorkflowExecution::find($waiting->id));
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_the_journal_guard_still_refuses_an_ordinary_delete(): void
    {
        $run = $this->runFinished(1);

        $this->expectException(RuntimeException::class);
        AgentRunStep::where('agent_run_id', $run->id)->firstOrFail()->delete();
    }

    public function test_it_is_scheduled_daily_and_paused_under_essential_only_cron(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'agents-prune-history');

        $this->assertNotNull($event);
        $this->assertStringContainsString('agents:prune-history', (string) $event->command);
        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => false]);
        $this->assertFalse(EssentialCron::isEssential($event));
        $this->assertTrue(EssentialCron::isPaused('agents-prune-history'));
        $this->assertContains('agents-prune-history', EssentialCron::enginePaused());

        // N-03: the owner's engine switch turns retention back on with the rest of the engine.
        config(['dot_cron.engine_enabled' => true]);
        $this->assertTrue(EssentialCron::isEssential($event));
        $this->assertFalse(EssentialCron::isPaused('agents-prune-history'));
    }

    public function test_a_chat_quiet_past_its_period_goes_with_its_messages_and_a_recent_one_stays(): void
    {
        $chat = fn (int $daysAgo) => tap(AgentSession::factory()->create(['agent_deployment_id' => $this->deployment->id, 'organization_id' => $this->deployment->organization_id]), function (AgentSession $session) use ($daysAgo) {
            AgentMessage::create(['organization_id' => $session->organization_id, 'session_id' => $session->id, 'role' => 'user', 'content' => 'Hello']);
            AgentMessage::where('session_id', $session->id)->toBase()->update(['created_at' => now()->subDays($daysAgo)]);
            AgentSession::whereKey($session->id)->toBase()->update(['updated_at' => now()->subDays($daysAgo)]);
        });
        $old = $chat(400);
        $recent = $chat(10);
        // Started long ago but still talked in recently: it stays.
        $revived = $chat(500);
        AgentMessage::create(['organization_id' => $revived->organization_id, 'session_id' => $revived->id, 'role' => 'user', 'content' => 'Back again']);
        AgentSession::whereKey($revived->id)->toBase()->update(['updated_at' => now()->subDays(500)]);

        $this->artisan('agents:prune-history')->expectsOutputToContain('1 chat(s)')->assertSuccessful();

        $this->assertDatabaseMissing('agent_sessions', ['id' => $old->id]);
        $this->assertDatabaseMissing('agent_messages', ['session_id' => $old->id]);
        $this->assertDatabaseHas('agent_sessions', ['id' => $recent->id]);
        $this->assertDatabaseHas('agent_sessions', ['id' => $revived->id]);
        $this->assertSame(2, AgentMessage::withoutGlobalScopes()->where('session_id', $revived->id)->count());
    }
}

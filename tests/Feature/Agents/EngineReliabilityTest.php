<?php

namespace Tests\Feature\Agents;

use App\Actions\Agents\StartRunAction;
use App\DTOs\Agents\StartRunData;
use App\Jobs\RunAgentStep;
use App\Jobs\SweepStuckRuns;
use App\Models\AgentDeployment;
use App\Models\AgentEffect;
use App\Models\AgentRun;
use App\Models\AgentRunStep;
use App\Models\AgentTeam;
use App\Models\AgentTeamMember;
use App\Models\AgentWorkflow;
use App\Models\Organization;
use App\Models\User;
use App\Models\WorkflowExecution;
use App\Models\WorkflowStep;
use App\Services\Models\ScriptedGateway;
use App\Services\Runs\DelegationReturn;
use App\Services\Runs\Journal;
use App\Services\Runs\RunStepper;
use App\Services\Runs\RunSweeper;
use App\Services\Workflows\WorkflowConductor;
use App\Services\Workflows\WorkflowGraph;
use App\Services\Workflows\WorkflowSettlement;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** EA-3: lost wake-ups, half-written bookkeeping and check-then-act races in the run engine. */
class EngineReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $owner;

    private AgentDeployment $first;

    private AgentDeployment $second;

    private ScriptedGateway $model;

    protected function setUp(): void
    {
        parent::setUp();

        config(['prism.default_provider' => 'scripted']);
        $this->model = app(ScriptedGateway::class);
        $this->owner = User::factory()->create();
        $this->organization = Organization::factory()->create(['owner_id' => $this->owner->id]);
        $this->organization->users()->attach($this->owner, ['role' => 'owner']);
        session(['current_organization_id' => $this->organization->id]);
        $this->actingAs($this->owner);

        foreach (['first', 'second'] as $name) {
            $this->{$name} = AgentDeployment::factory()->create(['organization_id' => $this->organization->id, 'status' => 'active', 'name' => ucfirst($name), 'enable_memory' => false, 'autonomy_level' => 4]);
        }
    }

    private function start(AgentDeployment $agent, string $input = 'Do the report'): AgentRun
    {
        return app(StartRunAction::class)->execute($agent->fresh(), new StartRunData($input, 'manual'))->refresh();
    }

    private function team(): void
    {
        $team = AgentTeam::create(['organization_id' => $this->organization->id, 'name' => 'Reporting', 'supervisor_deployment_id' => $this->first->id]);
        AgentTeamMember::create(['organization_id' => $this->organization->id, 'agent_team_id' => $team->id, 'agent_deployment_id' => $this->second->id, 'responsibility' => 'Checks the figures']);
    }

    /** @return array{0: AgentRun, 1: AgentRun, 2: AgentEffect} A supervisor, its teammate and the effect between them. */
    private function waitingPair(string $parentStatus): array
    {
        Queue::fake();
        $parent = $this->start($this->first);
        $parent->forceFill(['status' => $parentStatus, 'updated_at' => now()->subHour()])->saveQuietly();
        $child = AgentRun::create(['organization_id' => $this->organization->id, 'agent_deployment_id' => $this->second->id, 'config_version_id' => $this->second->published_version_id, 'parent_run_id' => $parent->id, 'trigger_type' => 'delegation', 'status' => AgentRun::COMPLETED, 'output' => 'Figures checked.', 'input' => 'y', 'limits' => []]);
        $effect = AgentEffect::create(['organization_id' => $this->organization->id, 'agent_run_id' => $parent->id, 'call_id' => 'a', 'tool_key' => 'delegate_task', 'idempotency_key' => 'k', 'status' => AgentEffect::WAITING, 'arguments' => [], 'child_run_id' => $child->id]);
        Queue::fake();

        return [$parent, $child, $effect];
    }

    // F-04 ─────────────────────────────────────────────────────────────────

    public function test_a_teammate_finishing_while_the_supervisor_settles_into_waiting_still_wakes_it(): void
    {
        Queue::fake();
        $this->team();
        $this->model->call('delegate_task', ['teammate' => $this->second->id, 'task' => 'Check the figures.']);
        $parent = $this->start($this->first);
        $stepper = app(RunStepper::class);

        $stepper->advance($parent->id); // the model asks for the teammate
        $stepper->advance($parent->id); // the teammate is handed the work
        $child = AgentRun::where('parent_run_id', $parent->id)->firstOrFail();

        // The teammate finishes after the supervisor saw it waiting, and before WAITING_AGENT is written.
        $raced = false;
        AgentRun::updating(function (AgentRun $run) use ($parent, $child, &$raced) {
            if (! $raced && $run->id === $parent->id && $run->status === AgentRun::WAITING_AGENT) {
                $raced = true;
                $child->forceFill(['status' => AgentRun::COMPLETED, 'output' => 'Figures checked.'])->saveQuietly();
                $this->assertTrue(app(DelegationReturn::class)->back($child), 'The teammate reports back.');
            }
        });
        Queue::fake();

        $this->assertSame(RunStepper::IDLE, $stepper->advance($parent->id));

        $this->assertTrue($raced);
        $this->assertSame(AgentRun::RUNNING, $parent->refresh()->status);
        $this->assertNull($parent->leased_until);
        Queue::assertPushed(RunAgentStep::class, fn (RunAgentStep $job) => $job->runId === $parent->id);
    }

    public function test_reporting_back_twice_answers_once(): void
    {
        [$parent, $child, $effect] = $this->waitingPair(AgentRun::WAITING_AGENT);

        $this->assertTrue(app(DelegationReturn::class)->back($child));
        $this->assertFalse(app(DelegationReturn::class)->back($child));

        $this->assertSame(AgentEffect::DONE, $effect->refresh()->status);
        $this->assertSame(1, AgentRunStep::where('agent_run_id', $parent->id)->where('kind', AgentRunStep::TOOL)->count());
        Queue::assertPushed(RunAgentStep::class, 1);
    }

    public function test_the_sweeper_returns_a_finished_teammate_nobody_reported(): void
    {
        [$parent, , $effect] = $this->waitingPair(AgentRun::WAITING_AGENT);

        $swept = app(RunSweeper::class)->sweep();

        $this->assertSame(1, $swept['returned']);
        $this->assertSame(AgentEffect::DONE, $effect->refresh()->status);
        $this->assertSame(AgentRun::RUNNING, $parent->refresh()->status);
        Queue::assertPushed(RunAgentStep::class, fn (RunAgentStep $job) => $job->runId === $parent->id);
    }

    public function test_the_sweeper_wakes_a_supervisor_whose_teammates_have_all_answered(): void
    {
        [$parent, , $effect] = $this->waitingPair(AgentRun::WAITING_AGENT);
        $effect->update(['status' => AgentEffect::DONE]);
        $parent->forceFill(['updated_at' => now()->subHour()])->saveQuietly();

        app(RunSweeper::class)->sweep();

        $this->assertSame(AgentRun::RUNNING, $parent->refresh()->status);
        Queue::assertPushed(RunAgentStep::class, 1);
    }

    public function test_a_supervisor_still_waiting_on_a_working_teammate_is_left_alone(): void
    {
        [$parent, $child] = $this->waitingPair(AgentRun::WAITING_AGENT);
        $child->forceFill(['status' => AgentRun::RUNNING])->saveQuietly();

        $this->assertSame(0, app(RunSweeper::class)->sweep()['returned']);
        $this->assertSame(AgentRun::WAITING_AGENT, $parent->refresh()->status);
    }

    // F-02 ─────────────────────────────────────────────────────────────────

    public function test_the_always_on_sweep_job_recovers_a_run_a_dead_worker_left(): void
    {
        Queue::fake();
        $run = $this->start($this->first);
        $run->forceFill(['status' => AgentRun::RUNNING, 'leased_until' => now()->subMinutes(5), 'lease_owner' => 'dead', 'updated_at' => now()->subMinutes(6)])->saveQuietly();
        $healthy = $this->start($this->first, 'Still working');
        $healthy->forceFill(['status' => AgentRun::RUNNING, 'leased_until' => now()->addMinute(), 'lease_owner' => 'alive', 'updated_at' => now()->subMinutes(6)])->saveQuietly();
        Queue::fake();

        app(SweepStuckRuns::class)->handle(app(RunSweeper::class));

        Queue::assertPushed(RunAgentStep::class, 1);
        Queue::assertPushed(RunAgentStep::class, fn (RunAgentStep $job) => $job->runId === $run->id);
    }

    public function test_the_sweeper_sees_a_step_already_waiting_on_the_database_queue(): void
    {
        $real = app('queue');
        Queue::fake();
        $queued = $this->start($this->first);
        $orphan = $this->start($this->first, 'Nobody queued me');
        foreach ([$queued, $orphan] as $run) {
            $run->forceFill(['status' => AgentRun::QUEUED, 'leased_until' => null, 'updated_at' => now()->subMinutes(10)])->saveQuietly();
        }
        Queue::swap($real);
        config(['agents.queue_connection' => 'agents']);

        // A real step for the first run, waiting on the database queue the sweeper reads.
        RunAgentStep::dispatch($queued->id, $this->organization->id);
        $this->assertSame(1, DB::table('jobs')->count());

        app(RunSweeper::class)->sweep();

        $runIds = DB::table('jobs')->pluck('payload')->map(fn ($p) => unserialize(json_decode($p, true)['data']['command'])->runId)->all();
        sort($runIds);
        $this->assertSame([$queued->id, $orphan->id], $runIds, 'the queued run is not queued twice; the orphan is queued once');
    }

    // F-03 ─────────────────────────────────────────────────────────────────

    public function test_a_run_finishing_during_the_holders_last_pass_is_not_missed(): void
    {
        Queue::fake();
        $workflow = AgentWorkflow::factory()->create(['organization_id' => $this->organization->id, 'created_by' => $this->owner->id]);
        foreach (['one', 'two'] as $id) {
            $workflow->nodes()->create(['uuid' => $id, 'organization_id' => $this->organization->id, 'agent_key' => 'agent', 'label' => $id, 'position_x' => 0, 'position_y' => 0, 'config' => ['deployment_id' => $this->first->id]]);
        }
        $workflow->connections()->create(['uuid' => 'line', 'organization_id' => $this->organization->id, 'from_node_uuid' => 'one', 'to_node_uuid' => 'two']);

        $execution = app(WorkflowConductor::class)->start($workflow, 'Prepare the report', $this->owner->id);

        // The holder's pass has looked at step one; then its run finishes and that run's wake-up arrives while the holder
        // still holds the execution.
        $settlement = app(RacingSettlement::class);
        $settlement->once = function () use ($execution) {
            AgentRun::where('workflow_execution_id', $execution->id)->get()->each->update(['status' => AgentRun::COMPLETED, 'output' => 'One done.']);
            app(WorkflowConductor::class)->advance($execution->id);
        };
        $this->app->instance(WorkflowSettlement::class, $settlement);

        app(WorkflowConductor::class)->advance($execution->id);

        $this->assertSame(WorkflowStep::COMPLETED, WorkflowStep::where('node_uuid', 'one')->value('status'));
        $this->assertNotSame(WorkflowStep::PENDING, WorkflowStep::where('node_uuid', 'two')->value('status'));
        $this->assertNull(WorkflowExecution::find($execution->id)->advancing_until);
    }

    // F-05 ─────────────────────────────────────────────────────────────────

    public function test_a_tool_result_that_cannot_be_journaled_is_not_marked_done(): void
    {
        Queue::fake();
        DB::table('agent_config_versions')->where('id', $this->first->published_version_id)
            ->update(['config' => encrypt(json_encode(['tools' => [['key' => 'calculator', 'mode' => 'auto']]]), false)]);
        $this->model->call('calculator', ['expression' => '2 + 2']);
        $run = $this->start($this->first);
        $stepper = app(RunStepper::class);
        $stepper->advance($run->id); // the model asks for the calculator

        $this->app->instance(Journal::class, new class extends Journal
        {
            public function write(AgentRun $run, string $kind, string $title, array $attributes = []): AgentRunStep
            {
                if ($kind === AgentRunStep::TOOL) {
                    throw new RuntimeException('disk full');
                }

                return parent::write($run, $kind, $title, $attributes);
            }
        });

        app(RunStepper::class)->advance($run->id);

        $effect = AgentEffect::where('agent_run_id', $run->id)->firstOrFail();
        $this->assertSame(AgentEffect::EXECUTING, $effect->status);
        $this->assertSame(0, AgentRunStep::where('agent_run_id', $run->id)->where('kind', AgentRunStep::TOOL)->count());
    }

    // F-08 ─────────────────────────────────────────────────────────────────

    public function test_a_run_cannot_take_a_place_while_another_is_being_counted_in(): void
    {
        Queue::fake();
        $run = $this->start($this->first);
        $lock = Cache::lock("agent-capacity:{$this->first->id}", 10);
        $this->assertTrue($lock->get());
        Queue::fake();

        $this->assertSame(RunStepper::LATER, app(RunStepper::class)->advance($run->id));
        $this->assertSame(AgentRun::QUEUED, $run->refresh()->status);
        Queue::assertPushed(RunAgentStep::class);

        $lock->release();
        app(RunStepper::class)->advance($run->id);
        $this->assertNotSame(AgentRun::QUEUED, $run->refresh()->status);
    }

    // F-10 ─────────────────────────────────────────────────────────────────

    public function test_a_journal_write_that_collides_on_its_sequence_is_tried_again(): void
    {
        Queue::fake();
        $run = $this->start($this->first);
        $before = AgentRunStep::where('agent_run_id', $run->id)->max('sequence');
        $attempts = 0;

        AgentRunStep::creating(function (AgentRunStep $step) use (&$attempts) {
            if (++$attempts === 1) {
                // Another writer takes the same sequence first.
                DB::table('agent_run_steps')->insert(['organization_id' => $step->organization_id, 'agent_run_id' => $step->agent_run_id, 'sequence' => $step->sequence, 'kind' => 'system', 'title' => 'Other', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $step = app(Journal::class)->write($run, AgentRunStep::SYSTEM, 'Mine');

        $this->assertSame(2, $attempts);
        $this->assertSame('Mine', $step->title);
        $this->assertGreaterThan((int) $before, $step->sequence);
    }
}

/** Lets a test act between the holder's last pass and its letting go. */
class RacingSettlement extends WorkflowSettlement
{
    public ?Closure $once = null;

    public function settle(WorkflowExecution $execution, WorkflowGraph $graph): void
    {
        if ($this->once !== null) {
            [$once, $this->once] = [$this->once, null];
            $once();
        }

        parent::settle($execution, $graph);
    }
}

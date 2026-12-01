<?php

namespace Tests\Feature;

use App\Http\Controllers\SchedulerProbeController;
use App\Jobs\AgentStepsHeartbeat;
use App\Jobs\QueueHeartbeat;
use App\Jobs\SweepStuckRuns;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SchedulerProbeTest extends TestCase
{
    public function test_probe_is_ok_while_the_heartbeats_are_fresh_and_503_otherwise(): void
    {
        $this->freezeTime();
        Cache::forever(SchedulerProbeController::SCHEDULER_KEY, now()->subSeconds(40)->toIso8601String());
        Cache::forever(QueueHeartbeat::KEY, now()->subMinutes(4)->toIso8601String());
        Cache::forever(AgentStepsHeartbeat::KEY, now()->subMinutes(3)->toIso8601String());

        $this->getJson('/up/scheduler')
            ->assertOk()
            ->assertJsonPath('agent_steps.age_seconds', 180)
            ->assertJsonPath('agent_steps.stale_after', SchedulerProbeController::QUEUE_STALE_SECONDS)
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('scheduler.age_seconds', 40)
            ->assertJsonPath('scheduler.stale_after', SchedulerProbeController::SCHEDULER_STALE_SECONDS);

        Cache::forever(SchedulerProbeController::SCHEDULER_KEY, now()->subMinutes(10)->toIso8601String());
        $this->getJson('/up/scheduler')->assertStatus(503)->assertJsonPath('status', 'stale');

        // A live scheduler cannot vouch for a dead worker.
        Cache::forever(SchedulerProbeController::SCHEDULER_KEY, now()->subSeconds(5)->toIso8601String());
        Cache::forever(QueueHeartbeat::KEY, now()->subMinutes(20)->toIso8601String());
        $this->getJson('/up/scheduler')->assertStatus(503)->assertJsonPath('queue.age_seconds', 1200);

        Cache::forget(SchedulerProbeController::SCHEDULER_KEY);
        Cache::forget(QueueHeartbeat::KEY);
        $this->getJson('/up/scheduler')->assertStatus(503)->assertJsonPath('scheduler.age_seconds', null);
    }

    public function test_a_dead_agent_steps_worker_is_stale_like_the_main_queue(): void
    {
        $this->freezeTime();
        Cache::forever(SchedulerProbeController::SCHEDULER_KEY, now()->subSeconds(5)->toIso8601String());
        Cache::forever(QueueHeartbeat::KEY, now()->subMinutes(1)->toIso8601String());
        Cache::forever(AgentStepsHeartbeat::KEY, now()->subMinutes(20)->toIso8601String());

        $this->getJson('/up/scheduler')->assertStatus(503)->assertJsonPath('agent_steps.age_seconds', 1200);
    }

    public function test_paused_engine_jobs_are_reported_without_turning_the_probe_red(): void
    {
        Cache::forever(SchedulerProbeController::SCHEDULER_KEY, now()->subSeconds(5)->toIso8601String());
        Cache::forever(QueueHeartbeat::KEY, now()->subMinutes(1)->toIso8601String());
        Cache::forever(AgentStepsHeartbeat::KEY, now()->subMinutes(1)->toIso8601String());

        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => false]);
        $this->getJson('/up/scheduler')->assertOk()->assertJsonPath('status', 'ok')
            ->assertJsonPath('engine.running', false)
            ->assertJsonPath('engine.paused', (array) config('dot_cron.engine'));

        config(['dot_cron.engine_enabled' => true]);
        $this->getJson('/up/scheduler')->assertOk()->assertJsonPath('engine.running', true)->assertJsonPath('engine.paused', []);
    }

    public function test_the_agent_steps_heartbeat_goes_to_the_agent_steps_worker(): void
    {
        config(['agents.queue_connection' => 'agents']);
        $job = new AgentStepsHeartbeat;
        $this->assertSame('agents', $job->connection);
        $this->assertSame('agent-steps', $job->queue);

        Cache::forget(AgentStepsHeartbeat::KEY);
        $job->handle();
        $this->assertNotNull(Cache::get(AgentStepsHeartbeat::KEY));
    }

    public function test_the_queue_heartbeat_offers_the_stuck_run_sweep_at_most_once_per_window(): void
    {
        Queue::fake();
        Cache::forget(SweepStuckRuns::GATE);

        (new QueueHeartbeat)->handle();
        (new QueueHeartbeat)->handle();

        Queue::assertPushed(SweepStuckRuns::class, 1);

        $this->travel(SweepStuckRuns::EVERY_SECONDS + 1)->seconds();
        (new QueueHeartbeat)->handle();
        Queue::assertPushed(SweepStuckRuns::class, 2);
    }

    public function test_probe_needs_no_authentication(): void
    {
        $this->getJson('/up/scheduler')->assertStatus(503);
    }

    public function test_queue_heartbeat_job_records_the_time_it_ran(): void
    {
        Queue::fake();
        Cache::forget(QueueHeartbeat::KEY);
        (new QueueHeartbeat)->handle();
        $this->assertNotNull(Cache::get(QueueHeartbeat::KEY));
    }
}

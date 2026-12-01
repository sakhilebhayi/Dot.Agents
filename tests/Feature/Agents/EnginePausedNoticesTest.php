<?php

namespace Tests\Feature\Agents;

use App\Livewire\Governance\ApprovalQueue;
use App\Livewire\Runs\RunCentre;
use App\Mail\ApprovalRequestedEmail;
use App\Models\AgentApproval;
use App\Models\AgentDeployment;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** While the owner's essential-cron order pauses the engine's scheduled jobs, the pages and mail that promise them say so. */
class EnginePausedNoticesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        $this->organization = Organization::factory()->create(['owner_id' => $owner->id]);
        $this->organization->users()->attach($owner, ['role' => 'owner']);
        session(['current_organization_id' => $this->organization->id]);
        $this->actingAs($owner);
    }

    public function test_the_run_centre_says_scheduled_triggers_are_paused(): void
    {
        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => false]);
        Livewire::test(RunCentre::class)->call('setTab', 'scheduled')->assertSee('Scheduled triggers are paused on this server');

        config(['dot_cron.engine_enabled' => true]);
        Livewire::test(RunCentre::class)->call('setTab', 'scheduled')->assertDontSee('Scheduled triggers are paused on this server');
    }

    public function test_the_running_tab_says_how_stuck_runs_are_recovered_while_the_sweep_is_paused(): void
    {
        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => false]);
        Livewire::test(RunCentre::class)->call('setTab', 'running')->assertSee('still picked up again by the queue heartbeat');
        Livewire::test(RunCentre::class)->call('setTab', 'failed')->assertDontSee('still picked up again by the queue heartbeat');

        config(['dot_cron.engine_enabled' => true]);
        Livewire::test(RunCentre::class)->call('setTab', 'running')->assertDontSee('still picked up again by the queue heartbeat');
    }

    public function test_the_approval_email_promises_automatic_rejection_only_while_expiry_runs(): void
    {
        $this->organization->forceFill(['timezone' => 'Africa/Johannesburg'])->save();
        $deployment = AgentDeployment::factory()->create(['organization_id' => $this->organization->id]);
        $approval = AgentApproval::factory()->create(['organization_id' => $this->organization->id, 'agent_deployment_id' => $deployment->id, 'expires_at' => now()->addDay()]);

        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => false]);
        $paused = (new ApprovalRequestedEmail($approval, $deployment))->render();
        $this->assertStringNotContainsString('If nobody answers before it expires', $paused);
        $this->assertStringNotContainsString('Answer by', $paused);
        $this->assertStringContainsString('does not expire on its own while scheduled work is paused', $paused);

        config(['dot_cron.engine_enabled' => true]);
        $running = (new ApprovalRequestedEmail($approval, $deployment))->render();
        $this->assertStringContainsString('If nobody answers before it expires', $running);
        $this->assertStringContainsString($approval->expires_at->copy()->setTimezone('Africa/Johannesburg')->format('j M Y, H:i').' SAST', $running);
    }

    public function test_the_approval_card_shows_a_deadline_with_its_time_zone_only_while_expiry_runs(): void
    {
        $this->organization->forceFill(['timezone' => 'Africa/Johannesburg'])->save();
        $deployment = AgentDeployment::factory()->create(['organization_id' => $this->organization->id]);
        $approval = AgentApproval::factory()->create(['organization_id' => $this->organization->id, 'agent_deployment_id' => $deployment->id, 'status' => 'pending', 'expires_at' => now()->addDay()]);

        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => false]);
        Livewire::test(ApprovalQueue::class)->call('selectApproval', $approval->id)
            ->assertDontSee('answer by')
            ->assertSee('does not expire on its own while scheduled work is paused');

        config(['dot_cron.engine_enabled' => true]);
        Livewire::test(ApprovalQueue::class)->call('selectApproval', $approval->id)
            ->assertSee('answer by '.$approval->expires_at->copy()->setTimezone('Africa/Johannesburg')->format('j M Y, H:i').' SAST')
            ->assertDontSee('does not expire on its own');
    }
}

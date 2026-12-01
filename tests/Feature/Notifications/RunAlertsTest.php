<?php

namespace Tests\Feature\Notifications;

use App\Actions\Agents\SaveTriggerAction;
use App\DTOs\Agents\SaveTriggerData;
use App\Events\AgentRunContractBreach;
use App\Models\AgentDeployment;
use App\Models\AgentRun;
use App\Models\AgentTask;
use App\Models\AgentTrigger;
use App\Models\Organization;
use App\Models\PlatformNotification;
use App\Models\UsageBudget;
use App\Models\User;
use App\Services\Runs\RunFinisher;
use App\Services\Triggers\TriggerFirer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** E-02: the people who look after an agent hear when its work fails, without a flood. */
class RunAlertsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $owner;

    private User $deployer;

    private AgentDeployment $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->deployer = User::factory()->create();
        $this->organization = Organization::factory()->create(['owner_id' => $this->owner->id]);
        $this->organization->users()->attach($this->owner, ['role' => 'owner']);
        $this->organization->users()->attach($this->deployer, ['role' => 'member']);
        session(['current_organization_id' => $this->organization->id]);
        $this->agent = AgentDeployment::factory()->create(['organization_id' => $this->organization->id, 'status' => 'active', 'enable_memory' => false, 'name' => 'Clerk', 'owner_id' => $this->owner->id, 'deployed_by' => $this->deployer->id]);
    }

    private function newRun(array $attributes = []): AgentRun
    {
        return AgentRun::create(['organization_id' => $this->organization->id, 'agent_deployment_id' => $this->agent->id, 'config_version_id' => $this->agent->published_version_id, 'trigger_type' => 'manual', 'status' => AgentRun::RUNNING, 'summary' => 'Count the stock', 'input' => 'x', 'limits' => [], 'started_at' => now(), ...$attributes])->fresh();
    }

    /** @return list<Email> what the array mailer actually sent */
    private function mails(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($sent) => $sent->getOriginalMessage())->values()->all();
    }

    private function bell(string $type, ?User $user = null): int
    {
        return PlatformNotification::withoutGlobalScope('organization')->where(['type' => $type, 'organization_id' => $this->organization->id])->when($user, fn ($q) => $q->where('user_id', $user->id))->count();
    }

    public function test_a_failed_run_tells_the_owner_and_the_deployer_in_the_bell_once_an_hour(): void
    {
        app(RunFinisher::class)->fail($this->newRun(), 'tool_failed', 'The stock sheet could not be read.');
        app(RunFinisher::class)->fail($this->newRun(), 'tool_failed', 'The stock sheet could not be read again.');

        $this->assertSame(1, $this->bell('run_failed', $this->owner));
        $this->assertSame(1, $this->bell('run_failed', $this->deployer));
        $item = PlatformNotification::withoutGlobalScope('organization')->where('type', 'run_failed')->first();
        $this->assertStringStartsWith('/runs/', $item->action_url);
        $this->assertSame([], $this->mails());
    }

    public function test_three_failures_in_an_hour_send_one_email(): void
    {
        foreach (range(1, 5) as $i) {
            app(RunFinisher::class)->fail($this->newRun(), 'tool_failed', "Failure {$i}");
        }

        $this->assertSame(1, $this->bell('agent_failing', $this->owner));
        $mails = $this->mails();
        $this->assertCount(2, $mails); // owner and deployer, once each
        $this->assertStringContainsString('Clerk has failed', $mails[0]->getSubject());
        $this->assertNotNull($mails[0]->getTextBody());
        $this->assertStringContainsString('/runs/', $mails[0]->getHtmlBody());
    }

    public function test_test_runs_cancellations_and_pauses_say_nothing(): void
    {
        app(RunFinisher::class)->fail($this->newRun(['is_test' => true]), 'tool_failed', 'Boom');
        app(RunFinisher::class)->stop($this->newRun(), AgentRun::CANCELLED, 'cancelled', 'Cancelled by a person.');
        app(RunFinisher::class)->stop($this->newRun(), AgentRun::STOPPED, 'agent_stopped', 'Clerk was paused.');

        $this->assertSame(0, PlatformNotification::withoutGlobalScope('organization')->count());
    }

    public function test_the_budget_stop_tells_the_people_who_pay_by_bell_and_email_once_a_day(): void
    {
        UsageBudget::create(['organization_id' => $this->organization->id, 'monthly_limit' => 10, 'warn_at_percent' => 80, 'stop_at_limit' => true]);

        app(RunFinisher::class)->stop($this->newRun(), AgentRun::STOPPED, 'business_budget', 'Stopped because of the budget.');
        app(RunFinisher::class)->stop($this->newRun(), AgentRun::STOPPED, 'business_budget', 'Stopped because of the budget.');

        $this->assertSame(1, $this->bell('budget_stop', $this->owner));
        $this->assertSame(0, $this->bell('budget_stop', $this->deployer), 'a member cannot manage billing');
        $this->assertCount(1, $this->mails());
        $this->assertSame($this->owner->email, $this->mails()[0]->getTo()[0]->getAddress());
    }

    public function test_a_trigger_that_cannot_start_work_is_reported_once_a_day(): void
    {
        $trigger = app(SaveTriggerAction::class)->execute(new SaveTriggerData($this->owner, $this->organization->id, AgentTrigger::AGENT, $this->agent->id, 'schedule', 'Daily', 'Write it.', ['frequency' => 'daily', 'time' => '08:00', 'timezone' => 'Africa/Johannesburg']))['trigger'];
        $this->agent->update(['status' => 'paused']);

        app(TriggerFirer::class)->fire($trigger, 'one');
        app(TriggerFirer::class)->fire($trigger, 'two');

        $this->assertNotNull($trigger->fresh()->last_error);
        $this->assertSame(1, $this->bell('trigger_failed', $this->owner));
        $this->assertSame(1, $this->bell('trigger_failed', $this->deployer));
        $this->assertSame([], $this->mails());
    }

    public function test_a_contract_breach_is_reported_once_an_hour(): void
    {
        $task = AgentTask::factory()->create(['organization_id' => $this->organization->id, 'agent_deployment_id' => $this->agent->id]);

        event(new AgentRunContractBreach($this->agent, $task, 'tool_calls', 55, 40));
        event(new AgentRunContractBreach($this->agent, $task, 'wall_clock', 620, 300));

        $this->assertSame(1, $this->bell('run_contract_breach', $this->owner));
        $this->assertStringContainsString('55 tool calls', PlatformNotification::withoutGlobalScope('organization')->where('type', 'run_contract_breach')->value('body'));
    }

    public function test_an_alert_with_nobody_to_tell_does_not_hold_the_hour_for_the_next_one(): void
    {
        // Both have left the business, so nobody can be told.
        $this->organization->users()->detach([$this->owner->id, $this->deployer->id]);
        app(RunFinisher::class)->fail($this->newRun(), 'tool_failed', 'Nobody looks after this agent yet.');
        $this->assertSame(0, $this->bell('run_failed'));

        $this->organization->users()->attach($this->owner, ['role' => 'owner']);
        app(RunFinisher::class)->fail($this->newRun(), 'tool_failed', 'Now someone does.');
        $this->assertSame(1, $this->bell('run_failed', $this->owner));
    }
}

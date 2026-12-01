<?php

namespace Tests\Feature\Notifications;

use App\Events\ApprovalRequested;
use App\Events\SkillApprovalRequested;
use App\Listeners\HandleSkillApprovalRequested;
use App\Listeners\SendApprovalNotification;
use App\Models\AgentDeployment;
use App\Models\AgentSkillApproval;
use App\Models\Organization;
use App\Models\PlatformNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** E-04: a skill approval no longer queues a listener typed for a different event. */
class SkillApprovalListenerTest extends TestCase
{
    use RefreshDatabase;

    public function test_send_approval_notification_listens_only_for_agent_approvals(): void
    {
        Event::fake();

        Event::assertListening(ApprovalRequested::class, SendApprovalNotification::class);
        Event::assertListening(SkillApprovalRequested::class, HandleSkillApprovalRequested::class);

        $listeners = collect(Event::getFacadeRoot()->dispatcher->getRawListeners()[SkillApprovalRequested::class] ?? [])->flatten()->all();
        $this->assertNotContains(SendApprovalNotification::class, $listeners);
    }

    public function test_a_skill_approval_reaches_the_admins_without_an_error(): void
    {
        $owner = User::factory()->create();
        $organization = Organization::factory()->create(['owner_id' => $owner->id]);
        $organization->users()->attach($owner->id, ['role' => 'owner', 'is_primary' => true, 'joined_at' => now()]);
        $deployment = AgentDeployment::factory()->create(['organization_id' => $organization->id]);
        $approval = AgentSkillApproval::factory()->create(['organization_id' => $organization->id, 'agent_deployment_id' => $deployment->id]);

        SkillApprovalRequested::dispatch($approval);

        $this->assertSame(1, PlatformNotification::withoutGlobalScope('organization')->where(['user_id' => $owner->id, 'type' => 'skill_approval_required', 'organization_id' => $organization->id])->count());
    }
}

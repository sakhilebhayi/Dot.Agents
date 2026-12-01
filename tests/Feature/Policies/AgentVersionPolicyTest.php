<?php

namespace Tests\Feature\Policies;

use App\Models\Agent;
use App\Models\AgentDeployment;
use App\Models\AgentVersion;
use App\Models\Organization;
use App\Models\User;
use App\Policies\AgentVersionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The view rule used to ask for an `agents` relation Organization does not have, so it threw for every non-admin. */
class AgentVersionPolicyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_member_sees_versions_of_agents_their_business_deployed_and_not_others(): void
    {
        $user = User::factory()->create();
        $organization = Organization::factory()->create(['owner_id' => $user->id]);
        $organization->users()->attach($user->id, ['role' => 'owner', 'is_primary' => true, 'joined_at' => now()]);

        $deployed = Agent::factory()->create();
        $other = Agent::factory()->create();
        AgentDeployment::factory()->create(['organization_id' => $organization->id, 'agent_id' => $deployed->id]);

        $policy = new AgentVersionPolicy;

        $this->assertTrue($policy->view($user, new AgentVersion(['agent_id' => $deployed->id])));
        $this->assertFalse($policy->view($user, new AgentVersion(['agent_id' => $other->id])));
    }
}

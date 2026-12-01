<?php

namespace Tests\Feature\Api;

use App\Models\AgentDeployment;
use App\Models\AgentSkill;
use App\Models\AgentSkillAssignment;
use App\Models\Organization;
use App\Models\User;
use App\Skills\Platform\SeoAnalyserSkill;
use App\Skills\Platform\SeoScoringHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Q-02: the legacy skills API says it is heuristic, and its SEO scoring is deterministic. */
class SkillExecutionHonestyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_execute_endpoint_says_its_answer_is_heuristic(): void
    {
        $user = User::factory()->withPersonalTeam()->create(['consent_records' => ['platform_terms' => ['accepted_at' => now()->toISOString()]]]);
        $organization = Organization::factory()->create(['owner_id' => $user->id]);
        $organization->users()->attach($user->id, ['role' => 'owner', 'is_primary' => true, 'joined_at' => now()]);
        $deployment = AgentDeployment::factory()->create(['organization_id' => $organization->id]);
        $skill = AgentSkill::factory()->create();
        AgentSkillAssignment::factory()->create([
            'agent_deployment_id' => $deployment->id,
            'skill_id' => $skill->id,
            'organization_id' => $organization->id,
            'is_enabled' => true,
        ]);

        $response = $this->withToken($user->createToken('t')->plainTextToken)
            ->withSession(['current_organization_id' => $organization->id])
            ->postJson("/api/v1/deployments/{$deployment->id}/skills/{$skill->id}/execute", ['trigger' => 'on_demand', 'input' => []]);

        $this->assertContains($response->status(), [201, 202], $response->getContent());
        $response->assertJsonPath('engine', 'heuristic');
    }

    #[Test]
    public function seo_keyword_priority_is_deterministic(): void
    {
        $skill = app(SeoAnalyserSkill::class);
        $priority = new \ReflectionMethod(SeoScoringHelper::class, 'priorityScore');

        $scores = array_map(fn () => $priority->invoke($skill, 'best running shoes', ['running', 'shoes']), range(1, 25));

        $this->assertCount(1, array_unique($scores));
    }
}

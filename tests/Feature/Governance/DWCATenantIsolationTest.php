<?php

namespace Tests\Feature\Governance;

use App\Models\Agent;
use App\Models\AgentDeployment;
use App\Models\Organization;
use App\Services\Governance\Audit\DWCAPhaseRunner;
use App\Services\Governance\DWCAAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** EA-1 G-05: one business's certification audit never writes onto the shared catalogue agent. */
class DWCATenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_audit_leaves_the_shared_agent_row_untouched(): void
    {
        $agent = Agent::factory()->create(['dwca_certification_level' => 0, 'maturity_level' => 0, 'dwca_certified_at' => null]);
        $organization = Organization::factory()->create();
        AgentDeployment::factory()->create(['organization_id' => $organization->id, 'agent_id' => $agent->id]);
        session(['current_organization_id' => $organization->id]);

        $phase = fn (string $key) => ['phase' => $key, 'score' => 99, 'failures' => [], 'checks' => ['has_assigned_skills' => true]];
        $runner = Mockery::mock(DWCAPhaseRunner::class);
        $runner->shouldReceive('run')->andReturn(collect(['phase1_discovery', 'phase2_skill_audit', 'phase4_quality', 'phase6_governance', 'phase7_delusion', 'phase8_memory', 'phase12_performance', 'phase13_scorecard'])->mapWithKeys(fn ($key) => [$key => $phase($key)])->all());
        $runner->shouldReceive('scores')->andReturn(array_fill(0, 8, 99));
        $this->app->instance(DWCAPhaseRunner::class, $runner);

        $report = app(DWCAAuditService::class)->auditOrganization($organization->id);

        $this->assertSame(6, $report['agent_results'][0]['certification_level']);
        $agent->refresh();
        $this->assertSame(0, (int) $agent->dwca_certification_level);
        $this->assertSame(0, (int) $agent->maturity_level);
        $this->assertNull($agent->dwca_certified_at);
    }
}

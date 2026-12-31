<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Agents\ScorecardViewer;
use App\Models\AgentDeployment;
use App\Models\AgentScorecard;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class ScorecardViewerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Organization $organization;

    private AgentDeployment $deployment;

    protected function setUp(): void
    {
        parent::setUp();
        // The component is #[Lazy]; Livewire::test() otherwise only renders
        // the placeholder and never calls mount().
        Livewire::withoutLazyLoading();

        $this->user = User::factory()->create();
        $this->organization = Organization::factory()->create(['owner_id' => $this->user->id]);
        $this->user->organizations()->attach($this->organization->id, ['role' => 'owner']);
        session(['current_organization_id' => $this->organization->id]);

        $this->deployment = AgentDeployment::factory()->create([
            'organization_id' => $this->organization->id,
            'status' => 'active',
        ]);
    }

    public function test_history_table_displays_the_real_tasks_completed_column(): void
    {
        $this->actingAs($this->user);

        // An older row, distinct from the "current" scorecard below, so its
        // value can only come from the History table -- never from the
        // current-period stat cards -- proving the table reads the real
        // column rather than accidentally matching the current period.
        AgentScorecard::factory()->create([
            'agent_deployment_id' => $this->deployment->id,
            'organization_id' => $this->organization->id,
            'period_start' => now()->subMonthNoOverflow()->startOfMonth()->toDateString(),
            'period_end' => now()->subMonthNoOverflow()->endOfMonth()->toDateString(),
            'tasks_completed' => 111222,
        ]);

        AgentScorecard::factory()->create([
            'agent_deployment_id' => $this->deployment->id,
            'organization_id' => $this->organization->id,
            'tasks_completed' => 999888,
        ]);

        Livewire::actingAs($this->user)
            ->test(ScorecardViewer::class, ['deploymentId' => $this->deployment->id])
            ->assertSee('111,222');
    }

    public function test_another_business_deployment_cannot_be_loaded_even_with_its_cache_warm(): void
    {
        $otherOwner = User::factory()->create();
        $other = Organization::factory()->create(['owner_id' => $otherOwner->id]);
        $otherOwner->organizations()->attach($other->id, ['role' => 'owner']);
        $theirs = AgentDeployment::factory()->create(['organization_id' => $other->id, 'status' => 'active']);

        // Warm the other business's cache for its own deployment.
        session(['current_organization_id' => $other->id]);
        Livewire::actingAs($otherOwner)->test(ScorecardViewer::class, ['deploymentId' => $theirs->id])->assertOk();

        session(['current_organization_id' => $this->organization->id]);
        Livewire::withoutLazyLoading();
        $this->expectException(ModelNotFoundException::class);
        Livewire::actingAs($this->user)->test(ScorecardViewer::class, ['deploymentId' => $theirs->id]);
    }

    public function test_the_deployment_id_cannot_be_changed_from_the_browser(): void
    {
        $theirs = AgentDeployment::factory()->create(['organization_id' => Organization::factory()->create()->id]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->user)
            ->test(ScorecardViewer::class, ['deploymentId' => $this->deployment->id])
            ->set('deploymentId', $theirs->id);
    }

    public function test_recalculate_never_touches_another_business_deployment(): void
    {
        $other = Organization::factory()->create();
        $theirs = AgentDeployment::factory()->create(['organization_id' => $other->id, 'status' => 'active']);
        Cache::put("scorecard_deployment_{$theirs->id}", $theirs, 300);

        try {
            Livewire::actingAs($this->user)->test(ScorecardViewer::class, ['deploymentId' => $theirs->id])->call('recalculate');
            $this->fail('Another business deployment was loaded.');
        } catch (ModelNotFoundException) {
            // Refused before any work.
        }
        $this->assertDatabaseMissing('agent_scorecards', ['agent_deployment_id' => $theirs->id]);
    }

    public function test_the_owner_can_recalculate_their_own_scorecard(): void
    {
        Livewire::actingAs($this->user)
            ->test(ScorecardViewer::class, ['deploymentId' => $this->deployment->id])
            ->call('recalculate')
            ->assertOk();
    }

    public function test_an_operator_cannot_recalculate(): void
    {
        $operator = User::factory()->create();
        $operator->organizations()->attach($this->organization->id, ['role' => 'operator']);

        Livewire::actingAs($operator)
            ->test(ScorecardViewer::class, ['deploymentId' => $this->deployment->id])
            ->assertOk()
            ->call('recalculate')
            ->assertForbidden();
    }
}

<?php

namespace Tests\Feature\Accessibility;

use App\Livewire\Agents\AgentSetup;
use App\Livewire\Dashboard\AgentDashboard;
use App\Livewire\Social\SocialDashboard;
use App\Livewire\Social\SocialInbox;
use App\Models\AgentDeployment;
use App\Models\AgentRun;
use App\Models\SocialAccount;
use App\Models\SocialConversation;
use App\Support\SocialPlatformConfig;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\MakesRoleScenarios;
use Tests\TestCase;

/** EA-8, U-R3/U-R5/A-R1: small copy and field wiring fixes inside the existing design. */
class CopyAndFieldWiringTest extends TestCase
{
    use MakesRoleScenarios;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Livewire::withoutLazyLoading();
        $this->setUpCompany();
        session(['current_organization_id' => $this->organization->id]);
    }

    public function test_a_failed_run_with_no_message_reads_name_failed_without_a_colon(): void
    {
        $agent = TenantContext::system(fn () => AgentDeployment::factory()->create(['organization_id' => $this->organization->id, 'status' => 'active', 'name' => 'Stock clerk']));
        TenantContext::system(fn () => AgentRun::create(['organization_id' => $agent->organization_id, 'agent_deployment_id' => $agent->id, 'config_version_id' => $agent->published_version_id, 'trigger_type' => 'manual', 'status' => AgentRun::FAILED, 'summary' => 'Count the stock', 'input' => 'x', 'limits' => [], 'started_at' => now()->subMinute(), 'finished_at' => now()]));

        Livewire::actingAs($this->memberWith('owner'))->test(AgentDashboard::class)
            ->assertSee('Stock clerk failed')
            ->assertDontSee('Stock clerk:');
    }

    public function test_platform_names_are_written_as_the_platforms_write_them(): void
    {
        $this->assertSame('WhatsApp', SocialPlatformConfig::name('whatsapp'));
        $this->assertSame('LinkedIn', SocialPlatformConfig::name('linkedin'));
        $this->assertSame('Facebook', SocialPlatformConfig::name('facebook'));

        $account = SocialAccount::factory()->create(['organization_id' => $this->organization->id, 'platform' => 'whatsapp', 'status' => 'active']);
        SocialConversation::factory()->create(['organization_id' => $this->organization->id, 'social_account_id' => $account->id, 'platform' => 'whatsapp']);

        Livewire::actingAs($this->memberWith('editor'))->test(SocialInbox::class)->assertSee('WhatsApp')->assertDontSee('Whatsapp');
    }

    public function test_average_response_shows_a_dash_when_there_is_no_data(): void
    {
        Livewire::actingAs($this->memberWith('owner'))->test(SocialDashboard::class)
            ->assertSeeHtml('<span>Average response</span><b>—</b>')
            ->assertDontSeeHtml('<b>0s</b>');
    }

    public function test_role_and_responsibility_errors_point_at_their_fields(): void
    {
        $agent = TenantContext::system(fn () => AgentDeployment::factory()->create(['organization_id' => $this->organization->id, 'status' => 'active']));

        $html = Livewire::actingAs($this->memberWith('owner'))->test(AgentSetup::class, ['deploymentId' => $agent->id])
            ->set('role', str_repeat('r', 121))
            ->set('responsibility', str_repeat('x', 501))
            ->call('save')
            ->assertHasErrors(['role', 'responsibility'])
            ->html();

        $this->assertMatchesRegularExpression('/<input[^>]*wire:model="role"[^>]*aria-invalid="true" aria-describedby="error-role"/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*wire:model.blur="responsibility"[^>]*aria-invalid="true" aria-describedby="error-responsibility"/', $html);
    }
}

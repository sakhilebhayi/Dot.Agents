<?php

namespace Tests\Feature\Accessibility;

use App\Livewire\Social\ConnectedAccounts;
use App\Livewire\Social\ConnectPlatformWizard;
use App\Livewire\Social\LeadPipeline;
use App\Livewire\Social\SentimentMonitor;
use App\Livewire\Social\SocialDashboard;
use App\Livewire\Social\SocialInbox;
use App\Livewire\Social\SocialPostManager;
use App\Models\SocialAccount;
use App\Models\SocialConversation;
use App\Models\SocialLead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\MakesRoleScenarios;
use Tests\TestCase;

/** EA-6, U-04: the Social pages sit in the Signal shell, one h1 each, no legacy palette classes. */
class SocialPagesRenderTest extends TestCase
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

    private function assertSignal(string $html): void
    {
        $this->assertSame(1, substr_count($html, '<h1'), 'one page heading');
        $this->assertDoesNotMatchRegularExpression('/\b(bg-white|text-gray-\d+|dark:[a-z])/', $html);
    }

    public function test_each_social_page_renders_on_signal_tokens(): void
    {
        $editor = $this->memberWith('editor');
        $account = SocialAccount::factory()->create(['organization_id' => $this->organization->id, 'platform' => 'facebook', 'status' => 'active']);
        $conversation = SocialConversation::factory()->create(['organization_id' => $this->organization->id, 'social_account_id' => $account->id]);
        SocialLead::factory()->create(['organization_id' => $this->organization->id]);

        foreach ([SocialDashboard::class, SentimentMonitor::class, LeadPipeline::class, ConnectedAccounts::class] as $component) {
            $this->assertSignal(Livewire::actingAs($editor)->test($component)->html());
        }

        $this->assertSignal(Livewire::actingAs($editor)->test(SocialInbox::class)->call('openConversation', $conversation->id)->html());
        $this->assertSignal(Livewire::actingAs($editor)->test(SocialPostManager::class)->set('showCompose', true)->html());
        $this->assertSignal(Livewire::actingAs($editor)->test(ConnectedAccounts::class)->call('openManage', 'facebook')->html());
    }

    public function test_every_wizard_step_renders(): void
    {
        $editor = $this->memberWith('editor');

        foreach ([1, 2, 3, 4, 5] as $step) {
            $html = Livewire::actingAs($editor)->test(ConnectPlatformWizard::class)
                ->set('selectedPlatform', 'facebook')->set('connectionMode', 'advanced')->set('step', $step)
                ->html();
            $this->assertSignal($html);
            $this->assertStringContainsString('aria-current="step"', $html);
        }
    }
}

<?php

namespace Tests\Feature\Privacy;

use App\Actions\Agents\StartRunAction;
use App\DTOs\Agents\StartRunData;
use App\Livewire\Organizations\OrganizationSettings;
use App\Models\AgentDeployment;
use App\Models\AgentRun;
use App\Models\Organization;
use App\Models\User;
use App\Services\Models\ScriptedGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-2 D-02: a business can have personal details taken out before a conversation reaches the model provider. */
class ModelMinimisationTest extends TestCase
{
    use RefreshDatabase;

    private const QUESTION = 'Reply to thandi@example.com, phone 082 123 4567, ID 8001015009087';

    private function ask(bool $redact): array
    {
        config(['prism.default_provider' => 'scripted']);
        $model = app(ScriptedGateway::class)->say('Done.');
        $deployment = AgentDeployment::factory()->create(['status' => 'active', 'enable_memory' => false]);
        $deployment->organization->update(['settings' => ['redact_pii' => $redact]]);

        $run = app(StartRunAction::class)->execute($deployment, new StartRunData(self::QUESTION))->refresh();
        $this->assertSame(AgentRun::COMPLETED, $run->status);

        return [$model->requests[0]->messages, $run];
    }

    public function test_by_default_the_provider_sees_the_conversation_as_written(): void
    {
        [$messages] = $this->ask(false);

        $this->assertSame(self::QUESTION, end($messages)['text']);
    }

    public function test_with_the_setting_on_the_provider_sees_no_email_phone_or_id_number(): void
    {
        [$messages, $run] = $this->ask(true);

        $this->assertSame('Reply to [email removed], phone [phone number removed], ID [ID number removed]', end($messages)['text']);
        // The business's own record keeps what was really asked.
        $this->assertSame(self::QUESTION, $run->input);
    }

    public function test_the_business_settings_page_switches_it_on_and_keeps_other_settings(): void
    {
        $owner = User::factory()->create();
        $organization = Organization::factory()->create(['owner_id' => $owner->id, 'settings' => ['keep' => 'me']]);
        $organization->users()->attach($owner->id, ['role' => 'owner', 'is_primary' => true, 'joined_at' => now()]);
        session(['current_organization_id' => $organization->id]);
        $this->actingAs($owner);

        Livewire::test(OrganizationSettings::class)
            ->assertSet('redactPii', false)
            ->assertSee('Remove email addresses, phone numbers, ID numbers and card numbers')
            ->set('redactPii', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['keep' => 'me', 'redact_pii' => true], $organization->fresh()->settings);
    }
}

<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Agents\AgentChat;
use App\Models\AgentDeployment;
use App\Models\AgentSession;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-1 D-03: a chat belongs to the person who started it. */
class AgentChatOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private AgentDeployment $deployment;

    private AgentSession $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->organization = Organization::factory()->create();
        session(['current_organization_id' => $this->organization->id]);
        $this->deployment = AgentDeployment::factory()->create(['organization_id' => $this->organization->id, 'status' => 'active']);
        $author = $this->member('operator');
        $this->theirs = AgentSession::factory()->create(['organization_id' => $this->organization->id, 'agent_deployment_id' => $this->deployment->id, 'user_id' => $author->id]);
    }

    private function member(string $role): User
    {
        $user = User::factory()->create();
        $this->organization->users()->attach($user->id, ['role' => $role, 'joined_at' => now()]);

        return $user;
    }

    public function test_another_member_and_a_viewer_cannot_open_a_colleagues_chat(): void
    {
        foreach (['operator', 'agent_manager', 'viewer'] as $role) {
            $this->assertFalse(Gate::forUser($this->member($role))->allows('view', $this->theirs), "{$role} opened a colleague's chat.");
        }

        $this->assertFalse(Gate::forUser(User::factory()->create())->allows('view', $this->theirs));
    }

    public function test_the_author_and_the_businesss_owner_or_admin_can(): void
    {
        $this->assertTrue(Gate::forUser($this->theirs->user)->allows('view', $this->theirs));
        $this->assertTrue(Gate::forUser($this->member('admin'))->allows('view', $this->theirs));
        $this->assertTrue(Gate::forUser($this->member('owner'))->allows('view', $this->theirs));
    }

    public function test_the_browser_cannot_point_the_chat_at_someone_elses_session(): void
    {
        $other = $this->member('operator');

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($other)
            ->test(AgentChat::class, ['deploymentId' => $this->deployment->id])
            ->set('sessionId', $this->theirs->id);
    }

    public function test_the_browser_cannot_point_the_chat_at_another_agent(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->member('operator'))
            ->test(AgentChat::class, ['deploymentId' => $this->deployment->id])
            ->set('deploymentId', 999);
    }

    public function test_a_long_chat_shows_only_the_latest_messages_and_says_so(): void
    {
        $component = Livewire::actingAs($this->theirs->user)->test(AgentChat::class, ['deploymentId' => $this->deployment->id]);
        $sessionId = $component->get('sessionId');
        $rows = [];
        foreach (range(1, AgentChat::SHOWN + 5) as $i) {
            $rows[] = ['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'session_id' => $sessionId, 'role' => 'user', 'content' => sprintf('Message number %03d', $i), 'created_at' => now()->subMinutes(500 - $i), 'updated_at' => now()];
        }
        DB::table('agent_messages')->insert($rows);

        $component->call('$refresh')
            ->assertSee('Showing the latest '.AgentChat::SHOWN.' messages.')
            ->assertSee('Message number 205')
            ->assertSee('Message number 006')
            ->assertDontSee('Message number 005');
    }

    public function test_a_short_chat_shows_everything_without_the_note(): void
    {
        Livewire::actingAs($this->theirs->user)->test(AgentChat::class, ['deploymentId' => $this->deployment->id])
            ->assertDontSee('Showing the latest');
    }
}

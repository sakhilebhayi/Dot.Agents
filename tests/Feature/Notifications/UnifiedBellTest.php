<?php

namespace Tests\Feature\Notifications;

use App\Livewire\NotificationBell;
use App\Models\AgentApproval;
use App\Models\Organization;
use App\Models\PlatformNotification;
use App\Models\User;
use App\Notifications\AgentMessageNotification;
use App\Notifications\ApprovalAnsweredNotification;
use App\Notifications\BillingNotification;
use App\Notifications\BudgetNotification;
use App\Notifications\PlatformMessage;
use App\Services\Notifications\PlatformInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** E-01 / U-02: one in-app surface, per business, with working links. */
class UnifiedBellTest extends TestCase
{
    use RefreshDatabase;

    private User $person;

    private Organization $acme;

    private Organization $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->person = User::factory()->create(['consent_records' => ['platform_terms' => ['accepted_at' => now()->toISOString()]]]);
        $this->acme = Organization::factory()->create(['owner_id' => $this->person->id]);
        $this->other = Organization::factory()->create(['owner_id' => $this->person->id]);
        $this->acme->users()->attach($this->person->id, ['role' => 'owner', 'is_primary' => true, 'joined_at' => now()]);
        $this->other->users()->attach($this->person->id, ['role' => 'owner', 'is_primary' => false, 'joined_at' => now()]);
    }

    private function bellFor(Organization $organization): Testable
    {
        session(['current_organization_id' => $organization->id]);

        return Livewire::actingAs($this->person)->test(NotificationBell::class);
    }

    public function test_the_four_kinds_that_used_the_database_channel_now_reach_the_bell_for_the_right_business(): void
    {
        $approval = AgentApproval::factory()->create(['organization_id' => $this->acme->id, 'title' => 'Refund R120', 'status' => 'approved']);

        $this->person->notify(new BudgetNotification(80.0, 100.0, $this->acme->id));
        $this->person->notify(new ApprovalAnsweredNotification($approval));
        $this->person->notify(new AgentMessageNotification('Counter', 'Stock count', 'Count it by Friday.', 'run-uuid', $this->acme->id));
        $this->person->notify(new BillingNotification('payment_failed', $this->other));

        $this->assertSame(0, DB::table('notifications')->count());

        foreach (['budget_warning', 'approval_answered', 'agent_message'] as $type) {
            $this->assertSame(1, PlatformNotification::withoutGlobalScope('organization')->where(['type' => $type, 'user_id' => $this->person->id, 'organization_id' => $this->acme->id])->count(), $type);
        }
        $this->assertSame(1, PlatformNotification::withoutGlobalScope('organization')->where(['type' => 'billing', 'user_id' => $this->person->id, 'organization_id' => $this->other->id])->count());

        $this->bellFor($this->acme)
            ->assertSee('Agent spending is close to this month')
            ->assertSee('Refund R120')
            ->assertSee('Count it by Friday.')
            ->assertDontSee('Payment failed for Dot.Agents')
            ->assertSet('unreadCount', 3);

        $this->bellFor($this->other)->assertSee('Payment failed for Dot.Agents')->assertDontSee('Refund R120')->assertSet('unreadCount', 1);
        $this->assertSame(1, $this->person->unreadNotificationsCount($this->other->id));
    }

    public function test_an_item_is_a_link_with_its_label_and_opening_it_marks_it_read(): void
    {
        $item = app(PlatformInbox::class)->deliver($this->person->id, new PlatformMessage($this->acme->id, 'approval_required', 'Needs your answer', 'Body', actionUrl: '/governance/approvals?approval=x', actionLabel: 'Review now'));

        $this->bellFor($this->acme)
            ->assertSeeHtml('href="'.route('notifications.open', $item->uuid).'"')
            ->assertSee('Review now');

        session(['current_organization_id' => $this->acme->id]);
        $this->actingAs($this->person)->get(route('notifications.open', $item->uuid))->assertRedirect('/governance/approvals?approval=x');
        $this->assertNotNull($item->fresh()->read_at);
    }

    public function test_someone_else_cannot_open_your_item(): void
    {
        $item = app(PlatformInbox::class)->deliver($this->person->id, new PlatformMessage($this->acme->id, 't', 'Mine', 'Body', actionUrl: '/usage'));
        $stranger = User::factory()->create(['consent_records' => ['platform_terms' => ['accepted_at' => now()->toISOString()]]]);
        $this->acme->users()->attach($stranger->id, ['role' => 'member', 'is_primary' => true, 'joined_at' => now()]);

        session(['current_organization_id' => $this->acme->id]);
        $this->actingAs($stranger)->get(route('notifications.open', $item->uuid))->assertNotFound();
        $this->assertNull($item->fresh()->read_at);
    }

    public function test_only_links_inside_the_app_are_kept(): void
    {
        config(['app.url' => 'https://agents.example.test']);

        $this->assertSame('/runs/abc', PlatformInbox::safeUrl('/runs/abc'));
        $this->assertSame('/usage?x=1', PlatformInbox::safeUrl('https://agents.example.test/usage?x=1'));
        foreach (['javascript:alert(1)', 'JavaScript:alert(1)', 'data:text/html,hi', 'https://evil.test/usage', '//evil.test/x', '/\\evil.test', 'mailto:a@b.c', ''] as $bad) {
            $this->assertNull(PlatformInbox::safeUrl($bad), $bad);
        }

        $item = app(PlatformInbox::class)->deliver($this->person->id, new PlatformMessage($this->acme->id, 't', 'Bad', 'Body', actionUrl: 'javascript:alert(1)', actionLabel: 'Click'));
        $this->assertNull($item->action_url);
        $this->bellFor($this->acme)->assertDontSeeHtml('javascript:')->assertDontSee('Click');
    }

    public function test_mark_all_as_read_touches_only_the_open_business(): void
    {
        $inbox = app(PlatformInbox::class);
        $inbox->deliver($this->person->id, new PlatformMessage($this->acme->id, 't', 'A', 'Body'));
        $inbox->deliver($this->person->id, new PlatformMessage($this->other->id, 't', 'B', 'Body'));

        $this->bellFor($this->acme)->call('markAllAsRead')->assertSet('unreadCount', 0);

        $this->assertSame(1, $this->person->unreadNotificationsCount($this->other->id));
    }

    public function test_the_same_notification_id_is_stored_once(): void
    {
        $notification = new AgentMessageNotification('Counter', 'Hi', 'Hello', 'run-uuid', $this->acme->id);
        $notification->id = '6f1c1d38-6a43-5c55-9b6e-0c1f0d2a7a11';

        $this->person->notify($notification);
        $this->person->notify($notification);

        $this->assertSame(1, PlatformNotification::withoutGlobalScope('organization')->where('type', 'agent_message')->count());
    }
}

<?php

namespace Tests\Feature\Privacy;

use App\Actions\Agents\StartRunAction;
use App\Actions\Compliance\EraseUserDataAction;
use App\Actions\Jetstream\DeleteUser;
use App\DTOs\Agents\StartRunData;
use App\Models\AgentApproval;
use App\Models\AgentApprovalEvent;
use App\Models\AgentDeployment;
use App\Models\AgentEffect;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\AgentRunStep;
use App\Models\AgentSession;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Approvals\ApprovalDesk;
use App\Services\Runs\Journal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Tests\TestCase;

/** EA-2 D-01: erasure removes what a person wrote and what their own chats and runs produced. */
class UserErasureTest extends TestCase
{
    use RefreshDatabase;

    private User $person;

    private User $colleague;

    private AgentDeployment $deployment;

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn () => true);
        $this->person = User::factory()->create(['infodot_user_uuid' => 'infodot-1', 'consent_records' => ['platform_terms' => ['accepted_at' => now()->toISOString()]]]);
        $this->colleague = User::factory()->create();
        $this->deployment = AgentDeployment::factory()->create(['status' => 'active']);
        $this->deployment->organization->users()->attach($this->person->id, ['role' => 'member', 'is_primary' => true]);
        session(['current_organization_id' => $this->deployment->organization_id]);
    }

    private function runBy(User $by, string $input, ?int $sessionId = null, string $status = AgentRun::COMPLETED): AgentRun
    {
        $run = app(StartRunAction::class)->execute($this->deployment, new StartRunData($input, initiatedBy: $by->id, sessionId: $sessionId, deferred: true));
        app(Journal::class)->write($run, AgentRunStep::MODEL, 'Wrote an answer', ['payload' => ['message' => ['role' => 'assistant', 'text' => "Reply to {$input}"]]]);
        AgentEffect::create([
            'organization_id' => $run->organization_id, 'agent_run_id' => $run->id, 'call_id' => 'c-'.$run->id, 'tool_key' => 'notify_member',
            'idempotency_key' => 'k-'.$run->id, 'status' => AgentEffect::DONE, 'arguments' => ['to' => 'thandi@example.com'], 'result' => ['ok' => true],
        ]);
        $run->forceFill(['status' => $status, 'output' => "Answer to {$input}"])->save();

        return $run->refresh();
    }

    private function erase(): void
    {
        $this->actingAs($this->person);
        app(EraseUserDataAction::class)->execute($this->person, $this->person);
    }

    public function test_the_persons_runs_lose_their_words_but_keep_their_figures(): void
    {
        $mine = $this->runBy($this->person, 'My salary is R40 000');
        $theirs = $this->runBy($this->colleague, 'Quarterly report');
        $mine->forceFill(['cost' => 0.25, 'tokens_used' => 300])->save();

        $this->erase();

        $mine->refresh();
        $this->assertSame(AgentRun::ERASED, $mine->input);
        $this->assertSame(AgentRun::ERASED, $mine->output);
        $this->assertSame(AgentRun::ERASED, $mine->summary);
        $this->assertNotNull($mine->content_erased_at);
        $this->assertSame('0.250000', (string) $mine->cost);
        $this->assertSame(300, $mine->tokens_used);
        $this->assertTrue(AgentRunStep::where('agent_run_id', $mine->id)->get()->every(fn (AgentRunStep $step) => $step->payload === null));
        $this->assertSame(['erased' => true], AgentEffect::where('agent_run_id', $mine->id)->sole()->arguments);
        $this->assertNull(AgentEffect::where('agent_run_id', $mine->id)->sole()->result);

        $theirs->refresh();
        $this->assertSame('Quarterly report', $theirs->input);
        $this->assertSame('Reply to Quarterly report', AgentRunStep::where('agent_run_id', $theirs->id)->where('kind', AgentRunStep::MODEL)->sole()->payload['message']['text']);
    }

    public function test_runs_a_trigger_fired_are_not_the_creators_to_erase_but_their_own_work_and_its_delegations_are(): void
    {
        $fired = app(StartRunAction::class)->execute($this->deployment, new StartRunData('Webhook body: order 12', 'webhook', 'trigger-uuid', $this->person->id, deferred: true));
        $scheduled = app(StartRunAction::class)->execute($this->deployment, new StartRunData('Daily stock check', 'schedule', 'trigger-uuid-2', $this->person->id, deferred: true));
        $firedChild = app(StartRunAction::class)->execute($this->deployment, new StartRunData('Check order 12', 'delegation', initiatedBy: $this->person->id, parentRunId: $fired->id, deferred: true));
        $mine = $this->runBy($this->person, 'My own question');
        $myChild = app(StartRunAction::class)->execute($this->deployment, new StartRunData('Part of my question', 'delegation', initiatedBy: $this->person->id, parentRunId: $mine->id, deferred: true));

        $this->erase();

        $this->assertSame('Webhook body: order 12', $fired->fresh()->input);
        $this->assertSame('Daily stock check', $scheduled->fresh()->input);
        $this->assertSame('Check order 12', $firedChild->fresh()->input);
        $this->assertSame(AgentRun::ERASED, $mine->fresh()->input);
        $this->assertSame(AgentRun::ERASED, $myChild->fresh()->input);
    }

    public function test_the_persons_chats_are_emptied_and_their_runs_inside_them_erased(): void
    {
        $session = AgentSession::factory()->create(['user_id' => $this->person->id, 'agent_deployment_id' => $this->deployment->id, 'organization_id' => $this->deployment->organization_id, 'title' => 'Divorce questions']);
        AgentMessage::create(['session_id' => $session->id, 'role' => 'user', 'content' => 'I am getting divorced']);
        $other = AgentSession::factory()->create(['user_id' => $this->colleague->id, 'agent_deployment_id' => $this->deployment->id, 'organization_id' => $this->deployment->organization_id]);
        AgentMessage::create(['session_id' => $other->id, 'role' => 'user', 'content' => 'Stock levels']);
        $inChat = $this->runBy($this->colleague, 'Started by a colleague in the persons chat', $session->id);

        $this->erase();

        $this->assertSame(0, AgentMessage::where('session_id', $session->id)->count());
        $this->assertNull($session->fresh()->title);
        $this->assertSame(1, AgentMessage::where('session_id', $other->id)->count());
        $this->assertSame(AgentRun::ERASED, $inChat->fresh()->input);
    }

    public function test_the_notes_the_person_wrote_on_approvals_go_and_the_history_stays(): void
    {
        $approval = AgentApproval::factory()->create([
            'organization_id' => $this->deployment->organization_id, 'agent_deployment_id' => $this->deployment->id,
            'reviewed_by' => $this->person->id, 'reviewer_notes' => 'Approved because my manager is away',
        ]);
        app(ApprovalDesk::class)->record($approval, $this->person, 'approved', 'My manager is on sick leave');
        app(ApprovalDesk::class)->record($approval, $this->colleague, 'commented', 'Noted');

        $this->erase();

        $events = AgentApprovalEvent::orderBy('id')->get();
        $this->assertSame(['approved', 'commented'], $events->pluck('action')->all());
        $this->assertNull($events[0]->note);
        $this->assertSame($this->person->id, $events[0]->user_id);
        $this->assertSame('Noted', $events[1]->note);
        $this->assertNull($approval->fresh()->reviewer_notes);
    }

    public function test_work_still_under_way_is_stopped_and_the_account_unlinked_from_infodot(): void
    {
        $open = $this->runBy($this->person, 'Still going', status: AgentRun::RUNNING);

        $this->erase();

        $this->assertNotNull($open->fresh()->cancel_requested_at);
        $this->assertNull($this->person->fresh()->infodot_user_uuid);
        $this->assertStringEndsWith('@erased.invalid', $this->person->fresh()->email);
    }

    public function test_the_audit_trail_stays_and_records_the_erasure(): void
    {
        $this->runBy($this->person, 'Something private');
        $before = AuditLog::count();

        $this->erase();

        $this->assertGreaterThan($before, AuditLog::count());
        $this->assertStringContainsString('1 run(s)', AuditLog::where('event', 'compliance.data_erased')->sole()->description);
    }

    public function test_the_journal_guards_still_refuse_ordinary_edits_after_erasure_exists(): void
    {
        $run = $this->runBy($this->colleague, 'Untouched');
        $step = AgentRunStep::where('agent_run_id', $run->id)->firstOrFail();

        try {
            $step->update(['payload' => null]);
            $this->fail('A journal line was edited outside erasure.');
        } catch (RuntimeException) {
            $this->assertNotNull($step->fresh()->payload);
        }

        $event = AgentApprovalEvent::create(['organization_id' => $run->organization_id, 'agent_approval_id' => AgentApproval::factory()->create()->id, 'user_id' => $this->colleague->id, 'action' => 'approved', 'note' => 'Fine']);
        $this->expectException(RuntimeException::class);
        $event->update(['note' => null]);
    }

    public function test_erasing_from_the_profile_needs_the_email_not_a_password(): void
    {
        $this->actingAs($this->person)
            ->post(route('privacy.erase'), ['confirm_email' => 'wrong@example.com'])
            ->assertSessionHasErrors('confirm_email');
        $this->assertNull($this->person->fresh()->erased_at);

        $this->actingAs($this->person)
            ->post(route('privacy.erase'), ['confirm_email' => $this->person->email])
            ->assertRedirect('/');
        $this->assertNotNull($this->person->fresh()->erased_at);
    }

    public function test_deleting_an_account_erases_the_same_content_first(): void
    {
        $session = AgentSession::factory()->create(['user_id' => $this->person->id, 'agent_deployment_id' => $this->deployment->id, 'organization_id' => $this->deployment->organization_id]);
        AgentMessage::create(['session_id' => $session->id, 'role' => 'user', 'content' => 'Private']);
        $run = $this->runBy($this->person, 'Private run');

        app(DeleteUser::class)->delete($this->person);

        $this->assertNull($this->person->fresh());
        $this->assertSame(0, AgentMessage::where('session_id', $session->id)->count());
        $this->assertSame(AgentRun::ERASED, $run->fresh()->input);
    }
}

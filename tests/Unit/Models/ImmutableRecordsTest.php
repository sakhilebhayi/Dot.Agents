<?php

namespace Tests\Unit\Models;

use App\Actions\Agents\StartRunAction;
use App\DTOs\Agents\StartRunData;
use App\Models\AgentApproval;
use App\Models\AgentApprovalEvent;
use App\Models\AgentDeployment;
use App\Models\AgentRunStep;
use App\Models\DecisionLog;
use App\Services\Approvals\ApprovalDesk;
use App\Services\Runs\Journal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/** EA-1 G-06: history that governance relies on is written once. */
class ImmutableRecordsTest extends TestCase
{
    use RefreshDatabase;

    private function approvalEvent(): AgentApprovalEvent
    {
        app(ApprovalDesk::class)->record(AgentApproval::factory()->create(), null, 'requested', 'Held for review.');

        return AgentApprovalEvent::firstOrFail();
    }

    private function journalLine(): AgentRunStep
    {
        $deployment = AgentDeployment::factory()->create(['status' => 'active']);
        $run = app(StartRunAction::class)->execute($deployment, new StartRunData('Go', deferred: true));
        app(Journal::class)->write($run, AgentRunStep::SYSTEM, 'Started');

        return AgentRunStep::where('agent_run_id', $run->id)->firstOrFail();
    }

    public function test_approval_history_cannot_be_rewritten(): void
    {
        $event = $this->approvalEvent();

        $this->expectException(RuntimeException::class);
        $event->update(['note' => 'Nothing to see.']);
    }

    public function test_approval_history_cannot_be_deleted(): void
    {
        $event = $this->approvalEvent();

        $this->expectException(RuntimeException::class);
        $event->delete();
    }

    public function test_a_decision_cannot_be_rewritten_or_deleted_but_can_be_reviewed(): void
    {
        $log = DecisionLog::factory()->create(['decision_summary' => 'Refund the customer.']);

        $log->update(['human_reviewed' => true, 'human_verdict' => 'correct', 'final_outcome' => 'approved']);
        $this->assertSame('approved', $log->fresh()->final_outcome);

        try {
            $log->update(['decision_summary' => 'Do nothing.']);
            $this->fail('A decision was rewritten.');
        } catch (RuntimeException) {
            $this->assertSame('Refund the customer.', $log->fresh()->decision_summary);
        }

        $this->expectException(RuntimeException::class);
        $log->delete();
    }

    public function test_a_run_journal_line_takes_its_cost_but_nothing_else(): void
    {
        $step = $this->journalLine();

        $step->update(['cost' => 0.0123]);
        $this->assertSame('0.012300', (string) $step->fresh()->cost);

        try {
            $step->update(['title' => 'Something else']);
            $this->fail('A journal line was rewritten.');
        } catch (RuntimeException) {
            $this->assertSame('Started', $step->fresh()->title);
        }

        $this->expectException(RuntimeException::class);
        $step->delete();
    }
}

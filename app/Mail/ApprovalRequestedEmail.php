<?php

namespace App\Mail;

use App\Models\AgentApproval;
use App\Models\AgentDeployment;
use App\Support\ApprovalDeadline;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ApprovalRequestedEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly AgentApproval $approval,
        public readonly AgentDeployment $deployment,
    ) {
        // Queued only once the transaction that caused it has committed.
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "{$this->deployment->name} is waiting for your answer",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.approval-requested',
            text: 'emails.text.approval-requested',
            with: [
                'deploymentName' => $this->deployment->name,
                'agentName' => $this->deployment->agent->name ?? 'Agent',
                'taskDescription' => $this->approval->title,
                'reviewUrl' => route('governance.approvals', ['approval' => $this->approval->uuid]),
                // A deadline only while approvals:expire-overdue runs on this host (config/dot_cron.php), in the business's
                // time zone; otherwise a plain note that the request waits.
                'due' => ApprovalDeadline::due($this->approval),
                'waits' => ApprovalDeadline::pausedNote($this->approval),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}

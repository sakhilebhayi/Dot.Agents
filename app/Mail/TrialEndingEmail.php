<?php

namespace App\Mail;

use App\Models\Organization;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TrialEndingEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Organization $organization,
        public readonly ?string $trialEndsAt = null,
    ) {
        // Queued only once the transaction that caused it has committed.
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your Dot.Agents trial ends soon',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.trial-ending',
            text: 'emails.text.trial-ending',
            with: [
                'orgName' => $this->organization->name,
                'trialEndsAt' => $this->trialEndsAt
                    ? Carbon::parse($this->trialEndsAt)->format('M j, Y')
                    : null,
                'upgradeUrl' => route('billing.plans'),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}

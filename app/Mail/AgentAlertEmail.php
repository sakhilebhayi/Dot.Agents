<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The email form of an agent alert: what happened, the facts, and one link. Sent from the queued AgentAlertNotification. */
class AgentAlertEmail extends Mailable
{
    /** @param  array<string, string|null>  $facts */
    public function __construct(
        public readonly string $subjectLine,
        public readonly string $heading,
        public readonly string $intro,
        public readonly array $facts,
        public readonly string $actionUrl,
        public readonly string $actionLabel,
        public readonly string $tone = 'stop',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.agent-alert', text: 'emails.text.agent-alert');
    }
}

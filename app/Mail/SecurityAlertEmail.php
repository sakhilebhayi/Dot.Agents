<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A security notice to one person: something changed in how their account or business can be reached (an API key
 * made or revoked, a person removed). Sent from the queued SecurityNoticeNotification, always, whatever the person's
 * preferences, because these are the changes someone needs to be able to object to.
 */
class SecurityAlertEmail extends Mailable
{
    /** @param  array<string, string|null>  $facts */
    public function __construct(
        public readonly string $subjectLine,
        public readonly string $heading,
        public readonly string $intro,
        public readonly array $facts,
        public readonly string $actionUrl,
        public readonly string $actionLabel,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.security-alert', text: 'emails.text.security-alert');
    }
}

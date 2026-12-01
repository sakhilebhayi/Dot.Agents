<?php

namespace App\Mail;

use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PaymentFailedEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Organization $organization,
    ) {
        // Queued only once the transaction that caused it has committed.
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Payment failed for Dot.Agents',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.payment-failed',
            text: 'emails.text.payment-failed',
            with: [
                'orgName' => $this->organization->name,
                'billingUrl' => route('billing.index'),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}

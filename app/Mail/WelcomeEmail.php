<?php

namespace App\Mail;

use App\Models\Organization;
use App\Models\User;
use App\Support\CentralSignIn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WelcomeEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly Organization $organization,
    ) {
        // Queued only once the transaction that caused it has committed.
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Welcome to Dot.Agents',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.welcome',
            text: 'emails.text.welcome',
            with: [
                'userName' => $this->user->name,
                'orgName' => $this->organization->name,
                'loginUrl' => CentralSignIn::active() ? CentralSignIn::login() : url('/login'),
                'firstAgentUrl' => route('agents.create'),
                'marketplaceUrl' => route('marketplace'),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}

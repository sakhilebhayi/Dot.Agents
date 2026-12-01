<?php

namespace App\Notifications;

use App\Mail\AgentAlertEmail;
use App\Notifications\Channels\PlatformChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Something about a person's agents went wrong: a run failed, a trigger could not start work, a run broke its contract
 * or the business budget stopped it. Always in the bell; by email only when $email is given (the caller decides,
 * from its own de-duplication). Queued after the surrounding transaction commits, so no mail leaves for work that
 * rolled back, and the run's own worker never waits on a mail server.
 */
class AgentAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  array{subject: string, intro: string, facts?: array<string, string|null>, tone?: string}|null  $email */
    public function __construct(public readonly PlatformMessage $message, public readonly ?array $email = null)
    {
        $this->onQueue('notifications');
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $this->email === null ? [PlatformChannel::class] : [PlatformChannel::class, 'mail'];
    }

    public function toPlatform(object $notifiable): PlatformMessage
    {
        return $this->message;
    }

    public function toMail(object $notifiable): AgentAlertEmail
    {
        $email = (array) $this->email;

        return (new AgentAlertEmail(
            subjectLine: $email['subject'],
            heading: $this->message->title,
            intro: $email['intro'],
            facts: $email['facts'] ?? [],
            actionUrl: url((string) $this->message->actionUrl),
            actionLabel: $this->message->actionLabel ?? 'Open Dot.Agents',
            tone: $email['tone'] ?? 'stop',
        ))->to($notifiable->email);
    }
}

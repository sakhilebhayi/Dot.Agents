<?php

namespace App\Notifications;

use App\Mail\SecurityAlertEmail;
use App\Notifications\Channels\PlatformChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A change to who or what can reach a business: always by email and in the bell, never optional. Queued after the
 * change commits, so a change that rolled back sends nothing.
 *
 * @phpstan-type Facts array<string, string|null>
 */
class SecurityNoticeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  array<string, string|null>  $facts */
    public function __construct(public readonly PlatformMessage $message, public readonly string $subject, public readonly array $facts, public readonly bool $bell = true)
    {
        $this->onQueue('notifications');
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $this->bell ? [PlatformChannel::class, 'mail'] : ['mail'];
    }

    public function toPlatform(object $notifiable): PlatformMessage
    {
        return $this->message;
    }

    public function toMail(object $notifiable): SecurityAlertEmail
    {
        return (new SecurityAlertEmail(
            subjectLine: $this->subject,
            heading: $this->message->title,
            intro: $this->message->body,
            facts: $this->facts,
            actionUrl: url((string) $this->message->actionUrl),
            actionLabel: $this->message->actionLabel ?? 'Open Dot.Agents',
        ))->to($notifiable->email);
    }
}

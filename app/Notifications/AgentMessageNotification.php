<?php

namespace App\Notifications;

use App\Notifications\Channels\PlatformChannel;
use Illuminate\Notifications\Notification;

/** A message an agent sent a person, labelled as coming from the agent. */
class AgentMessageNotification extends Notification
{
    public function __construct(
        private readonly string $agent,
        private readonly string $subject,
        private readonly string $message,
        private readonly string $run,
        private readonly int $organizationId,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [PlatformChannel::class];
    }

    public function toPlatform(object $notifiable): PlatformMessage
    {
        return new PlatformMessage(
            organizationId: $this->organizationId,
            type: 'agent_message',
            title: "{$this->agent}: {$this->subject}",
            body: $this->message,
            actionUrl: route('runs.show', ['run' => $this->run], false),
            actionLabel: 'Open the run',
            data: ['agent' => $this->agent, 'subject' => $this->subject, 'run' => $this->run],
        );
    }
}

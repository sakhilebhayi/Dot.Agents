<?php

namespace App\Notifications;

use App\Models\AgentApproval;
use App\Notifications\Channels\PlatformChannel;
use Illuminate\Notifications\Notification;

/** Tells the person who deployed an agent how an approval was answered. */
class ApprovalAnsweredNotification extends Notification
{
    public function __construct(private readonly AgentApproval $approval) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [PlatformChannel::class];
    }

    public function toPlatform(object $notifiable): PlatformMessage
    {
        $answer = str_replace('_', ' ', (string) $this->approval->status);

        return new PlatformMessage(
            organizationId: (int) $this->approval->organization_id,
            type: 'approval_answered',
            title: "Approval {$answer}: {$this->approval->title}",
            body: "Someone answered an approval your agent asked for. The answer was: {$answer}.",
            actionUrl: route('governance.approvals', ['approval' => $this->approval->uuid], false),
            actionLabel: 'See the approval',
            data: ['approval_id' => $this->approval->id, 'answer' => $this->approval->status],
        );
    }
}

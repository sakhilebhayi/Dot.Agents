<?php

namespace App\Notifications\Channels;

use App\Notifications\PlatformMessage;
use App\Services\Notifications\PlatformInbox;
use Illuminate\Notifications\Notification;

/**
 * The one in-app surface. A notification that names this channel in via() lands in the bell (platform_notifications)
 * for the business it is about, instead of Laravel's separate `notifications` table that nothing reads.
 */
class PlatformChannel
{
    public function __construct(private readonly PlatformInbox $inbox) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! method_exists($notification, 'toPlatform') || ! isset($notifiable->id)) {
            return;
        }

        $message = $notification->toPlatform($notifiable);

        if ($message instanceof PlatformMessage) {
            $this->inbox->deliver((int) $notifiable->id, $message, $notification->id);
        }
    }
}

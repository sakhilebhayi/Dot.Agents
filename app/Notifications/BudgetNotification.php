<?php

namespace App\Notifications;

use App\Notifications\Channels\PlatformChannel;
use Illuminate\Notifications\Notification;

/** Spending has passed the warning point a business set for the month. */
class BudgetNotification extends Notification
{
    public function __construct(private readonly float $spent, private readonly float $limit, private readonly int $organizationId) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [PlatformChannel::class];
    }

    public function toPlatform(object $notifiable): PlatformMessage
    {
        return new PlatformMessage(
            organizationId: $this->organizationId,
            type: 'budget_warning',
            title: 'Agent spending is close to this month\'s budget',
            body: sprintf('Spent %s of the %s monthly budget.', number_format($this->spent, 2), number_format($this->limit, 2)),
            severity: 'warning',
            actionUrl: route('usage', absolute: false),
            actionLabel: 'See usage',
            data: ['spent' => round($this->spent, 2), 'limit' => $this->limit],
        );
    }
}

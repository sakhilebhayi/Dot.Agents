<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\PlatformMessage;
use App\Services\Notifications\PlatformInbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendPlatformNotification implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 10;

    public int $timeout = 60;

    public function __construct(
        public readonly int $userId,
        public readonly int $organizationId,
        public readonly string $type,
        public readonly string $title,
        public readonly string $message,
        public readonly string $severity = 'info',
        public readonly array $data = [],
        public readonly ?string $actionUrl = null,
        public readonly ?string $actionLabel = null
    ) {
        $this->onQueue('notifications');
        // Sent only once the change that caused it has committed (not the queue connection's after_commit, which run dispatch relies on).
        $this->afterCommit();
    }

    public function handle(PlatformInbox $inbox): void
    {
        $inbox->deliver($this->userId, new PlatformMessage(
            organizationId: $this->organizationId,
            type: $this->type,
            title: $this->title,
            body: $this->message,
            severity: $this->severity,
            actionUrl: $this->actionUrl,
            actionLabel: $this->actionLabel,
            data: $this->data,
        ));
    }

    public static function toAdmins(
        int $organizationId,
        string $type,
        string $title,
        string $message,
        string $severity = 'warning',
        array $data = [],
        ?string $actionUrl = null,
        ?string $actionLabel = null
    ): void {
        $admins = User::whereHas('organizations', fn ($q) => $q
            ->where('organizations.id', $organizationId)
            ->whereIn('organization_user.role', ['owner', 'admin'])
        )
            ->select('id')
            ->get();

        foreach ($admins as $admin) {
            dispatch(new self(
                userId: $admin->id,
                organizationId: $organizationId,
                type: $type,
                title: $title,
                message: $message,
                severity: $severity,
                data: $data,
                actionUrl: $actionUrl,
                actionLabel: $actionLabel
            ));
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('[SendPlatformNotification] Failed to deliver notification', [
            'user_id' => $this->userId,
            'type' => $this->type,
            'error' => $exception->getMessage(),
        ]);
    }
}

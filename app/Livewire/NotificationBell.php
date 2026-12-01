<?php

namespace App\Livewire;

use App\Models\PlatformNotification;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/** The bell: this person's notifications for the business they have open, never another business's. */
class NotificationBell extends Component
{
    /** Actions a read-only (viewer) role may still call; every other action is refused for it. */
    public const READ_ONLY_ACTIONS = ['markAsRead', 'markAllAsRead', 'refresh', '__dispatch'];

    #[Computed]
    public function notifications()
    {
        return $this->mine()->orderByDesc('created_at')->orderByDesc('id')->take(8)->get();
    }

    #[Computed]
    public function unreadCount(): int
    {
        return $this->mine()->whereNull('read_at')->count();
    }

    public function markAsRead(int $notificationId): void
    {
        $notification = $this->mine()->findOrFail($notificationId);

        $this->authorize('update', $notification);

        $notification->markAsRead();

        unset($this->notifications, $this->unreadCount);
    }

    #[On('notification-received')]
    public function refresh(): void
    {
        unset($this->notifications, $this->unreadCount);
    }

    public function markAllAsRead(): void
    {
        $this->mine()->whereNull('read_at')->update(['read_at' => now()]);

        unset($this->notifications, $this->unreadCount);
    }

    public function render()
    {
        return view('livewire.notification-bell');
    }

    /** @return Builder<PlatformNotification> */
    private function mine(): Builder
    {
        $user = auth()->user();
        $organizationId = TenantContext::id() ?? $user?->currentOrganization()?->id;

        return PlatformNotification::withoutGlobalScope('organization')
            ->where('user_id', $user?->id)
            ->where('organization_id', $organizationId);
    }
}

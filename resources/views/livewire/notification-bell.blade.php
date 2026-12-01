<div class="bell-host">
    {{-- dot-ui owns the open state (click, Escape, outside click, one menu at a time); this component only supplies the unread count and the list.
         An item with a destination is one link: opening it marks it read on the server and goes to a page inside this app. --}}
    <x-dot.bell :count="$this->unreadCount" id="notifications-panel">
        <div class="dh-panel__head">
            <span class="dh-panel__title">Notifications</span>
            @if($this->unreadCount > 0)
                <button type="button" wire:click="markAllAsRead" class="dh-mark">Mark all as read</button>
            @endif
        </div>

        @forelse($this->notifications as $notification)
            @php($label = $notification->data['action_label'] ?? null)
            <div wire:key="notification-{{ $notification->id }}" class="dh-panel__item bell-item" @unless($notification->read_at) data-unread @endunless>
                @if($notification->action_url)
                    <a href="{{ route('notifications.open', $notification->uuid) }}" class="bell-text bell-link">
                        <b>{{ $notification->title }}@unless($notification->read_at)<span class="sr">, unread</span>@endunless</b>
                        <span class="bell-body">{{ $notification->body }}</span>
                        <span class="bell-meta">
                            <time datetime="{{ $notification->created_at->toIso8601String() }}">{{ $notification->created_at->diffForHumans() }}</time>
                            <span class="bell-go">{{ $label ?: 'Open' }}</span>
                        </span>
                    </a>
                @else
                    <div class="bell-text">
                        <b>{{ $notification->title }}@unless($notification->read_at)<span class="sr">, unread</span>@endunless</b>
                        <p class="bell-body">{{ $notification->body }}</p>
                        <span class="bell-meta"><time datetime="{{ $notification->created_at->toIso8601String() }}">{{ $notification->created_at->diffForHumans() }}</time></span>
                    </div>
                @endif
                @unless($notification->read_at)
                    <button type="button" wire:click="markAsRead({{ $notification->id }})" class="dh-mark">Mark as read<span class="sr">: {{ $notification->title }}</span></button>
                @endunless
            </div>
        @empty
            <div class="dh-panel__empty">Nothing needs you in this business.</div>
        @endforelse
    </x-dot.bell>
</div>

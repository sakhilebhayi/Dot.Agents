@php $active = $this->activeConversation; @endphp

<x-sig.page title="Social inbox" sub="Messages and comments from your connected channels. Agents answer what they can; the rest waits here for a person.">
    <section class="card inbox" aria-label="Inbox">
        <div class="inbox-list">
            <div class="segmented" role="group" aria-label="Show">
                @foreach(['open' => 'Open', 'escalated' => 'Escalated', 'resolved' => 'Resolved', 'all' => 'All'] as $val => $lbl)
                    <button type="button" @class(['btn', 'small', 'quiet', 'is-on' => $filter === $val]) wire:click="$set('filter', '{{ $val }}')" aria-pressed="{{ $filter === $val ? 'true' : 'false' }}">{{ $lbl }}</button>
                @endforeach
            </div>

            @forelse($this->conversations as $conv)
                <button type="button" class="row inbox-row" wire:key="conversation-{{ $conv->id }}" wire:click="openConversation({{ $conv->id }})" aria-current="{{ $activeConversationId === $conv->id ? 'true' : 'false' }}">
                    <span class="row-main">
                        <b>{{ $conv->contact_name ?? $conv->contact_handle }}</b>
                        <span>{{ \App\Support\SocialPlatformConfig::name($conv->platform) }} · {{ ucfirst($conv->status) }}</span>
                    </span>
                    <span class="row-end">
                        <span class="mono">{{ $conv->last_message_at?->diffForHumans(short: true) }}</span>
                        @if($conv->sentiment === 'angry')
                            <span class="chip stop">Angry</span>
                        @elseif($conv->sentiment === 'frustrated')
                            <span class="chip hold">Frustrated</span>
                        @elseif($conv->is_lead)
                            <span class="chip clear">Lead</span>
                        @endif
                    </span>
                </button>
            @empty
                <div class="empty">No conversations here.</div>
            @endforelse

            @if($this->conversations->hasPages())
                <div class="card-body">{{ $this->conversations->links() }}</div>
            @endif
        </div>

        <div class="inbox-thread">
            @if($active)
                <div class="card-head">
                    <h2>{{ $active->contact_name ?? $active->contact_handle }} <span class="muted">· {{ \App\Support\SocialPlatformConfig::name($active->platform) }} · {{ ucfirst($active->channel_type) }}</span></h2>
                    <div class="post-meta">
                        @if($active->intent_score > 0)
                            <span class="chip clear">Intent <span class="num">{{ round($active->intent_score) }}%</span></span>
                        @endif
                        @if(! $active->is_escalated)
                            @writable
                                <button type="button" class="btn small" wire:click="escalate({{ $active->id }})" wire:loading.attr="disabled">Escalate</button>
                            @endwritable
                        @else
                            <span class="chip stop">Escalated</span>
                        @endif
                    </div>
                </div>

                <div class="messages" role="log" aria-label="Messages">
                    @foreach($active->messages as $msg)
                        <div @class(['message', 'out' => $msg->isOutbound()]) wire:key="message-{{ $msg->id }}">
                            <p>{{ $msg->content }}</p>
                            <small>
                                <time class="mono" datetime="{{ $msg->created_at->toIso8601String() }}">{{ $msg->created_at->format('H:i') }}</time>
                                @if($msg->is_ai_generated)
                                    <span>Written by an agent</span>
                                    @if($msg->was_disclosed_as_ai)<span>Disclosed as AI</span>@endif
                                @endif
                                @if($msg->isPendingApproval())
                                    <span class="chip hold">Waiting for approval</span>
                                @endif
                            </small>
                        </div>
                    @endforeach
                </div>

                <div class="reply">
                    <textarea class="textarea" aria-label="Reply" wire:model="replyContent" rows="2" placeholder="Write a reply" wire:keydown.cmd.enter="sendReply"></textarea>
                    @writable
                        <button type="button" class="btn primary" wire:click="sendReply" wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="sendReply">Send</span>
                            <span wire:loading wire:target="sendReply">Sending</span>
                        </button>
                    @endwritable
                </div>
            @else
                <div class="empty"><b>No conversation open</b>Choose one from the list to read it and reply.</div>
            @endif
        </div>
    </section>
</x-sig.page>

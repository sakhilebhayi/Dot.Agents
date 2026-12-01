@php
    $card = $this->scorecard;
    $health = $this->brandHealthScore;
    $healthState = $health >= 70 ? 'clear' : ($health >= 40 ? 'hold' : 'stop');
    $seconds = $card['response_time_avg_seconds'];
@endphp

<x-sig.page title="Social" sub="Conversations, leads, reputation and revenue from the social accounts you connected.">
    <x-slot:actions>
        <div class="segmented" role="group" aria-label="Period">
            @foreach(['7d' => '7 days', '30d' => '30 days', '90d' => '90 days'] as $key => $label)
                <button type="button" @class(['btn', 'small', 'quiet', 'is-on' => $timeframe === $key]) wire:click="setTimeframe('{{ $key }}')" wire:loading.attr="disabled" aria-pressed="{{ $timeframe === $key ? 'true' : 'false' }}">{{ $label }}</button>
            @endforeach
        </div>
        <a class="btn" href="{{ route('social.accounts') }}">Connect an account</a>
    </x-slot:actions>

    <div class="stats">
        <div class="stat"><span>Active leads</span><b>{{ number_format($card['active_leads']) }}</b><small>{{ $card['hot_leads'] }} hot</small></div>
        <div class="stat"><span>Converted</span><b>{{ $card['lead_conversion_rate'] }}%</b><small>{{ $card['total_conversions'] }} {{ Str::plural('conversion', $card['total_conversions']) }}</small></div>
        <div class="stat"><span>Revenue</span><b>${{ number_format($card['total_revenue'], 0) }}</b><small>{{ $card['upsell_conversions'] }} {{ Str::plural('upsell', $card['upsell_conversions']) }}</small></div>
        <div class="stat"><span>Sentiment</span><b>{{ number_format($card['sentiment_health_score'], 1) }}/100</b><small>Brand health</small></div>
        <div class="stat"><span>Average response</span><b>{{ $seconds === null ? '—' : ($seconds < 60 ? round($seconds).'s' : round($seconds / 60).'m') }}</b><small>{{ $card['connected_accounts'] }} {{ Str::plural('channel', $card['connected_accounts']) }}</small></div>
    </div>

    <div class="grid two">
        <section class="card" aria-labelledby="social-attention">
            <div class="card-head"><h2 id="social-attention">Needs attention</h2><a class="btn small quiet" href="{{ route('social.inbox') }}">Open the inbox</a></div>
            @forelse($this->urgentConversations as $conv)
                <div class="row" wire:key="urgent-{{ $conv->id }}">
                    <div class="row-main">
                        <b>{{ $conv->contact_name ?? $conv->contact_handle }}</b>
                        <span>{{ \App\Support\SocialPlatformConfig::name($conv->platform) }} · {{ $conv->last_message_at?->diffForHumans() }}</span>
                    </div>
                    <div class="post-meta">
                        @if($conv->sentiment === 'angry')
                            <span class="chip stop">Angry</span>
                        @elseif($conv->sentiment === 'frustrated')
                            <span class="chip hold">Frustrated</span>
                        @elseif($conv->is_escalated)
                            <span class="chip hold">Escalated</span>
                        @endif
                        @if($conv->priority === 'urgent')
                            <span class="chip stop">Urgent</span>
                        @endif
                    </div>
                </div>
            @empty
                <div class="empty">Nothing needs you. Every conversation is in hand.</div>
            @endforelse
        </section>

        <div class="grid">
            <section class="card" aria-labelledby="social-health">
                <div class="card-head"><h2 id="social-health">Brand health</h2><span class="muted">30 days</span></div>
                <div class="row">
                    <div class="row-main"><b class="num">{{ round($health) }}/100</b></div>
                    <span class="lamp {{ $healthState }}"><i aria-hidden="true"></i>{{ $health >= 70 ? 'Healthy' : ($health >= 40 ? 'At risk' : 'Critical') }}</span>
                </div>
            </section>

            <section class="card" aria-labelledby="social-hot">
                <div class="card-head"><h2 id="social-hot">Hot leads</h2><a class="btn small quiet" href="{{ route('social.leads') }}">All leads</a></div>
                @forelse($this->hotLeads as $lead)
                    <div class="row" wire:key="hot-{{ $lead->id }}">
                        <div class="row-main">
                            <b>{{ $lead->contact_name ?? $lead->contact_handle }}</b>
                            <span>{{ \App\Support\SocialPlatformConfig::name($lead->platform) }} · {{ ucfirst(str_replace('_', ' ', $lead->intent_level)) }}</span>
                        </div>
                        <span class="row-end num">{{ round($lead->lead_score) }}</span>
                    </div>
                @empty
                    <div class="empty">No hot leads yet.</div>
                @endforelse
            </section>

            @if($this->pendingPosts->count() > 0)
                <a class="notice hold" href="{{ route('social.posts') }}">{{ $this->pendingPosts->count() }} {{ Str::plural('post', $this->pendingPosts->count()) }} waiting for approval. Review them.</a>
            @endif
        </div>
    </div>
</x-sig.page>

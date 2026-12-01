@php
    $health = $this->brandHealthScore;
    $healthState = $health >= 70 ? 'clear' : ($health >= 40 ? 'hold' : 'stop');
    $healthWord = $health >= 70 ? 'Excellent' : ($health >= 55 ? 'Good' : ($health >= 40 ? 'At risk' : 'Critical'));
    $sentimentConfig = [
        'positive' => ['tone' => 'clear', 'label' => 'Positive'],
        'neutral' => ['tone' => '', 'label' => 'Neutral'],
        'concerned' => ['tone' => 'hold', 'label' => 'Concerned'],
        'frustrated' => ['tone' => 'hold', 'label' => 'Frustrated'],
        'angry' => ['tone' => 'stop', 'label' => 'Angry'],
    ];
    $total = max(1, array_sum($this->sentimentBreakdown));
@endphp

<x-sig.page title="Sentiment" sub="How people feel about the business across your social channels, and what still needs a person.">
    <x-slot:actions>
        <div class="segmented" role="group" aria-label="Period">
            @foreach(['1h' => '1 hour', '24h' => '24 hours', '7d' => '7 days', '30d' => '30 days'] as $key => $label)
                <button type="button" @class(['btn', 'small', 'quiet', 'is-on' => $timeframe === $key]) wire:click="setTimeframe('{{ $key }}')" wire:loading.attr="disabled" aria-pressed="{{ $timeframe === $key ? 'true' : 'false' }}">{{ $label }}</button>
            @endforeach
        </div>
    </x-slot:actions>

    <div class="grid two">
        <section class="card" aria-labelledby="sentiment-mix">
            <div class="card-head"><h2 id="sentiment-mix">Sentiment mix</h2></div>
            <div class="card-body">
                @foreach($this->sentimentBreakdown as $sentiment => $count)
                    @php $pct = round($count / $total * 100); $cfg = $sentimentConfig[$sentiment] ?? ['tone' => '', 'label' => ucfirst($sentiment)]; @endphp
                    <div class="share">
                        <span>{{ $cfg['label'] }}</span>
                        <span class="share-track" aria-hidden="true"><i class="{{ $cfg['tone'] }}" style="width: {{ $pct }}%"></i></span>
                        <span class="num">{{ number_format($count) }}</span>
                        <span class="num">{{ $pct }}%</span>
                    </div>
                @endforeach
            </div>
        </section>

        <section class="card" aria-labelledby="sentiment-health">
            <div class="card-head"><h2 id="sentiment-health">Brand health</h2><span class="lamp {{ $healthState }}"><i aria-hidden="true"></i>{{ $healthWord }}</span></div>
            <div class="stats side-stats flush">
                <div class="stat"><span>Score</span><b>{{ round($health) }}/100</b></div>
                <div class="stat"><span>Average sentiment</span><b>{{ round($this->averageSentimentScore, 1) }}/100</b></div>
            </div>
        </section>
    </div>

    <section class="card gap-top" aria-labelledby="sentiment-escalations">
        <div class="card-head"><h2 id="sentiment-escalations">Escalations not yet handled</h2><span class="num muted">{{ $this->unhandledEscalations->count() }}</span></div>
        @forelse($this->unhandledEscalations as $score)
            <div class="row" wire:key="escalation-{{ $score->id }}">
                <div class="row-main">
                    <b>{{ $score->socialConversation?->contact_name ?? 'Brand mention' }}</b>
                    <span>{{ $score->summary }}</span>
                    <span>{{ $score->scored_at->diffForHumans() }} · {{ ucfirst($score->sentiment) }}</span>
                </div>
                <span @class(['chip', $score->score < 30 ? 'stop' : 'hold'])><span class="num">{{ round($score->score) }}/100</span></span>
                @writable
                    <button type="button" class="btn small" wire:click="markHandled({{ $score->id }})" wire:loading.attr="disabled">Mark handled</button>
                @endwritable
            </div>
        @empty
            <div class="empty">No escalations waiting. Every one has been handled.</div>
        @endforelse
    </section>
</x-sig.page>

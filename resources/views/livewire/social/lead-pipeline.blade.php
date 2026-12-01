@php
    $intentTone = ['high_intent' => 'clear', 'ready_to_buy' => 'clear', 'considering' => 'running', 'interested' => 'hold', 'browsing' => ''];
    $statusTone = ['converted' => 'clear', 'qualified' => 'running', 'new' => 'hold'];
@endphp

<x-sig.page title="Leads" sub="People your social channels found who might buy. Qualify them, score them and see them convert.">
    @if($this->hotLeadCount > 0)
        <x-slot:actions>
            <span class="chip stop">{{ $this->hotLeadCount }} hot {{ Str::plural('lead', $this->hotLeadCount) }}</span>
        </x-slot:actions>
    @endif

    <div class="stats" aria-label="Pipeline">
        @foreach($this->pipeline as $stage => $count)
            <div class="stat"><span>{{ ucfirst(str_replace('_', ' ', $stage)) }}</span><b>{{ number_format($count) }}</b></div>
        @endforeach
    </div>

    <section class="card" aria-label="Leads">
        <div class="filters">
            <label class="field">
                <span>Intent</span>
                <select class="select" wire:model.live="intentLevel">
                    <option value="all">All intent levels</option>
                    <option value="high_intent">High intent</option>
                    <option value="ready_to_buy">Ready to buy</option>
                    <option value="considering">Considering</option>
                    <option value="interested">Interested</option>
                    <option value="browsing">Browsing</option>
                </select>
            </label>
            <label class="field">
                <span>Platform</span>
                <select class="select" wire:model.live="platform">
                    <option value="all">All platforms</option>
                    <option value="facebook">Facebook</option>
                    <option value="instagram">Instagram</option>
                    <option value="linkedin">LinkedIn</option>
                    <option value="x">X</option>
                    <option value="whatsapp">WhatsApp</option>
                </select>
            </label>
            <label class="field">
                <span>Sort by</span>
                <select class="select" wire:model.live="sortBy">
                    <option value="lead_score">Lead score</option>
                    <option value="intent_score">Intent score</option>
                    <option value="last_touch_at">Last touch</option>
                </select>
            </label>
        </div>

        <div class="table-scroll" tabindex="0" role="region" aria-label="Leads table, scrolls sideways">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Contact</th>
                        <th scope="col">Platform</th>
                        <th scope="col">Intent</th>
                        <th scope="col">Lead score</th>
                        <th scope="col">Status</th>
                        <th scope="col">Suggested next</th>
                        <th scope="col"><span class="sr">Action</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($this->leads as $lead)
                        <tr wire:key="lead-{{ $lead->id }}">
                            <td>
                                <b>{{ $lead->contact_name ?? $lead->contact_handle }}</b>
                                @if($lead->company)<div class="muted">{{ $lead->company }}</div>@endif
                            </td>
                            <td><span class="chip">{{ \App\Support\SocialPlatformConfig::name($lead->platform) }}</span></td>
                            <td><span class="chip {{ $intentTone[$lead->intent_level] ?? '' }}">{{ ucfirst(str_replace('_', ' ', $lead->intent_level)) }}</span></td>
                            <td>
                                <span class="score-cell">
                                    <span class="share-track" aria-hidden="true"><i class="{{ $lead->lead_score >= 80 ? 'clear' : ($lead->lead_score >= 50 ? 'hold' : '') }}" style="width: {{ min(100, max(0, $lead->lead_score)) }}%"></i></span>
                                    <span class="num">{{ round($lead->lead_score) }}</span>
                                </span>
                            </td>
                            <td><span class="chip {{ $statusTone[$lead->status] ?? '' }}">{{ ucfirst($lead->status) }}</span></td>
                            <td>
                                <span class="post-meta">
                                    @foreach(array_slice($lead->recommended_actions ?? [], 0, 2) as $action)
                                        <span class="chip">{{ ucfirst(str_replace('_', ' ', $action)) }}</span>
                                    @endforeach
                                </span>
                            </td>
                            <td class="right">
                                @if($lead->status === 'new')
                                    @writable
                                        <button type="button" class="btn small" wire:click="qualify({{ $lead->id }})" wire:loading.attr="disabled">Qualify</button>
                                    @endwritable
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7"><div class="empty"><b>No leads yet</b>Connect a social account and put a lead generation agent on duty.</div></td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($this->leads->hasPages())
            <div class="card-body">{{ $this->leads->links() }}</div>
        @endif
    </section>
</x-sig.page>

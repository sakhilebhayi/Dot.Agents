@php
    use App\Livewire\Social\ConnectPlatformWizard;
    $goals = ConnectPlatformWizard::goals();
    $features = ConnectPlatformWizard::aiFeatures();
    $autonomy = ConnectPlatformWizard::autonomyLevels();
@endphp

<x-sig.page title="Social accounts" sub="The social accounts agents may work in: conversations, leads and customer support.">
    <x-slot:actions>
        <a class="btn primary" href="{{ route('social.connect') }}">Connect an account</a>
    </x-slot:actions>

    @if(session('success'))
        <div class="notice clear" role="status">{{ session('success') }}</div>
    @endif

    <div class="platforms">
        @foreach($this->platformStatus as $platform => $info)
            <section @class(['card', 'is-managing' => $managing === $platform]) aria-labelledby="platform-{{ $platform }}" wire:key="platform-{{ $platform }}">
                <div class="card-head">
                    <div class="post-meta">
                        <span class="platform-mark" aria-hidden="true">{{ $info['icon'] }}</span>
                        <h2 id="platform-{{ $platform }}">{{ $info['label'] }}</h2>
                    </div>
                    <span @class(['lamp', 'clear' => $info['connected'], 'off' => ! $info['connected']])><i aria-hidden="true"></i>{{ $info['connected'] ? 'Connected' : 'Not connected' }}</span>
                </div>

                @if($info['connected'])
                    <div class="row"><span class="row-main muted">Pages</span><span class="num">{{ $info['page_count'] }}</span></div>
                    <div class="row"><span class="row-main muted">Last synced</span><span>{{ $info['last_synced'] ? $info['last_synced']->diffForHumans() : 'Never' }}</span></div>
                    @if($info['settings'])
                        <div class="row"><span class="row-main muted">Autonomy</span><span>Level {{ $info['settings']->autonomy_level }}: {{ $autonomy[$info['settings']->autonomy_level]['label'] ?? '' }}</span></div>
                    @endif
                    @if($info['settings'] && $info['settings']->goals)
                        <div class="card-body post-meta">
                            @foreach(array_slice($info['settings']->goals, 0, 3) as $goalKey)
                                <span class="chip">{{ $goals[$goalKey]['label'] ?? $goalKey }}</span>
                            @endforeach
                            @if(count($info['settings']->goals) > 3)
                                <span class="chip">{{ count($info['settings']->goals) - 3 }} more</span>
                            @endif
                        </div>
                    @endif

                    <div class="sheet-foot">
                        @writable
                            <button type="button" class="btn danger" wire:click="disconnect('{{ $platform }}')" wire:confirm="Disconnect {{ $info['short'] }}? Your agent will lose access to this account.">Disconnect</button>
                        @endwritable
                        @if($managing === $platform)
                            <button type="button" class="btn" wire:click="closeManage" aria-expanded="true" aria-controls="manage-{{ $platform }}">Done</button>
                        @else
                            @writable
                                <button type="button" class="btn" wire:click="openManage('{{ $platform }}')" aria-expanded="false">Settings</button>
                            @endwritable
                        @endif
                    </div>
                @else
                    <div class="card-body">
                        <a class="btn" href="{{ route('social.connect') }}">Connect {{ $info['short'] }}</a>
                    </div>
                @endif

                @if($managing === $platform && $info['connected'])
                    <div class="card-body plate" id="manage-{{ $platform }}">
                        @if($settingsSaved)
                            <p class="notice clear" role="status">Settings saved.</p>
                        @endif

                        <fieldset class="choice-group">
                            <legend class="label">Business goals</legend>
                            @foreach($goals as $key => $goal)
                                <label class="check-line"><input type="checkbox" wire:model="editGoals" value="{{ $key }}"> {{ $goal['label'] }}</label>
                            @endforeach
                        </fieldset>

                        <fieldset class="choice-group">
                            <legend class="label">What the agent may do</legend>
                            @foreach($features as $key => $feature)
                                <label class="check-line"><input type="checkbox" wire:model="editFeatures" value="{{ $key }}"> {{ $feature['label'] }}</label>
                            @endforeach
                        </fieldset>

                        <label class="field">
                            <span>Autonomy</span>
                            <select class="select" wire:model.number="editAutonomy">
                                @foreach($autonomy as $level => $levelInfo)
                                    <option value="{{ $level }}">Level {{ $level }}: {{ $levelInfo['label'] }}</option>
                                @endforeach
                            </select>
                        </label>

                        <button type="button" class="btn primary" wire:click="saveSettings" wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="saveSettings">Save settings</span>
                            <span wire:loading wire:target="saveSettings">Saving</span>
                        </button>
                    </div>
                @endif
            </section>
        @endforeach
    </div>
</x-sig.page>

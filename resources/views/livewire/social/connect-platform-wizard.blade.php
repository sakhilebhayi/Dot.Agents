@php
    $platforms = \App\Livewire\Social\ConnectPlatformWizard::platforms();
    $goals = \App\Livewire\Social\ConnectPlatformWizard::goals();
    $aiFeatures = \App\Livewire\Social\ConnectPlatformWizard::aiFeatures();
    $perms = \App\Livewire\Social\ConnectPlatformWizard::permissionsList();
    $autonomy = \App\Livewire\Social\ConnectPlatformWizard::autonomyLevels();
    $platformAccess = \App\Livewire\Social\ConnectPlatformWizard::platformAccess();
    $meta = $platforms[$selectedPlatform] ?? null;
    $steps = [1 => 'Platform', 2 => 'Authorise', 3 => 'Goals', 4 => 'Capabilities', 5 => 'Review'];
    $riskTone = ['low' => 'clear', 'medium' => 'hold', 'high' => 'stop'];
@endphp

<x-sig.page title="Connect a social account" sub="Five short steps: the platform, how to connect, what it is for, what the agent may do, and a last look." narrow>
    <nav aria-label="Setup steps">
        <ol class="steps">
            @foreach($steps as $n => $label)
                <li @class(['done' => $n < $step]) @if($n === $step) aria-current="step" @endif>
                    <button type="button" @if($n < $step) wire:click="jumpToStep({{ $n }})" @else disabled @endif>
                        <span class="num" aria-hidden="true">{{ $n }}</span>
                        <span class="label">{{ $label }}</span>
                        @if($n < $step)<span class="sr">, done</span>@endif
                    </button>
                </li>
            @endforeach
        </ol>
    </nav>

    @if($step === 1)
        <section class="plate" aria-labelledby="wizard-step">
            <div>
                <h2 id="wizard-step">Which platform?</h2>
                <p class="muted">The agent works on the platform you choose here.</p>
            </div>
            <div class="choices">
                @foreach($platforms as $platform => $option)
                    <button type="button" class="platform-pick" wire:click="selectPlatform('{{ $platform }}')" wire:key="pick-{{ $platform }}">
                        <span class="platform-mark" aria-hidden="true">{{ $option['icon'] }}</span>
                        <b>{{ $option['label'] }}</b>
                        @if(in_array($platform, $this->connectedPlatforms))
                            <span class="lamp clear"><i aria-hidden="true"></i>Connected</span>
                        @endif
                    </button>
                @endforeach
                <div class="platform-pick" aria-disabled="true">
                    <span class="platform-mark" aria-hidden="true">wa</span>
                    <b>WhatsApp Business</b>
                    <span class="muted">Coming later</span>
                </div>
            </div>
        </section>
    @endif

    @if($step === 2 && $meta)
        <section class="plate" aria-labelledby="wizard-step">
            <div>
                <h2 id="wizard-step">Authorise {{ $meta['short'] }}</h2>
                <p class="muted">What Dot.Agents will be able to do on your behalf.</p>
            </div>

            <div class="card card-body">
                <h3>Dot.Agents asks permission to</h3>
                <ul class="access">
                    @foreach($platformAccess[$selectedPlatform] ?? [] as $access)
                        <li>{{ $access }}</li>
                    @endforeach
                </ul>
            </div>

            <fieldset class="choice-group">
                <legend class="label">How to connect</legend>
                <div class="choices">
                    <label class="choice">
                        <input type="radio" name="connection-mode" value="quick" wire:click="$set('connectionMode','quick')" @checked($connectionMode === 'quick')>
                        <span><b>Quick connect</b><span>Recommended. Uses the Dot.Agents app, so there is nothing to set up.</span></span>
                    </label>
                    <label class="choice">
                        <input type="radio" name="connection-mode" value="advanced" wire:click="$set('connectionMode','advanced')" @checked($connectionMode === 'advanced')>
                        <span><b>Your own app</b><span>Connect through your business's own developer app on {{ $meta['short'] }}.</span></span>
                    </label>
                </div>
            </fieldset>

            @if($connectionMode === 'advanced')
                <div class="card card-body">
                    <p class="muted">
                        Create an app in the <a href="{{ \App\Livewire\Organizations\SocialCredentials::$platforms[$selectedPlatform]['docs'] ?? '#' }}" target="_blank" rel="noopener noreferrer">{{ $meta['short'] }} developer console</a>
                        and set its redirect address to <code class="mono">{{ route('social.auth.callback', ['platform' => $selectedPlatform]) }}</code>
                    </p>
                    <div class="pair-fields gap-top">
                        <label class="field">
                            <span>App or client ID</span>
                            <input class="input mono" wire:model="advClientId" type="text" autocomplete="off" spellcheck="false" required @invalid('advClientId')>
                            <x-input-error for="advClientId" />
                        </label>
                        <label class="field">
                            <span>App or client secret</span>
                            <input class="input mono" wire:model="advClientSecret" type="password" autocomplete="new-password" required @invalid('advClientSecret')>
                            <x-input-error for="advClientSecret" />
                        </label>
                    </div>
                </div>
            @endif
        </section>
    @endif

    @if($step === 3)
        <section class="plate" aria-labelledby="wizard-step">
            <div>
                <h2 id="wizard-step">What is it for?</h2>
                <p class="muted">The agent weighs its work against the goals you pick.</p>
            </div>
            @error('selectedGoals')
                <p class="notice stop" id="{{ \App\Support\FieldError::id('selectedGoals') }}" role="alert">{{ $message }}</p>
            @enderror
            <fieldset class="choice-group" @invalid('selectedGoals')>
                <legend class="sr">Goals</legend>
                <div class="choices">
                    @foreach($goals as $key => $goal)
                        <label class="choice" wire:key="goal-{{ $key }}">
                            <input type="checkbox" wire:model="selectedGoals" value="{{ $key }}">
                            <span><b>{{ $goal['label'] }}</b><span>{{ $goal['desc'] }}</span></span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        </section>
    @endif

    @if($step === 4)
        <section class="plate" aria-labelledby="wizard-step">
            <div>
                <h2 id="wizard-step">What may the agent do?</h2>
                <p class="muted">Choose its work, its permissions and how much it does on its own.</p>
            </div>

            <fieldset class="choice-group">
                <legend class="label">Work</legend>
                <div class="choices">
                    @foreach($aiFeatures as $key => $feature)
                        <label class="choice" wire:key="feature-{{ $key }}">
                            <input type="checkbox" wire:model="enabledFeatures" value="{{ $key }}">
                            <span><b>{{ $feature['label'] }}</b><span>{{ $feature['desc'] }}</span></span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <section class="card" aria-labelledby="wizard-perms">
                <div class="card-head"><h3 id="wizard-perms">Permissions</h3><span class="muted">High-risk actions need a person's approval by default.</span></div>
                <fieldset class="choice-group" aria-labelledby="wizard-perms">
                @foreach($perms as $key => $perm)
                    <label class="row check" wire:key="perm-{{ $key }}">
                        <input type="checkbox" wire:model="enabledPermissions" value="{{ $key }}">
                        <span class="row-main"><b>{{ $perm['label'] }}</b></span>
                        <span class="chip {{ $riskTone[$perm['risk']] ?? '' }}">{{ ucfirst($perm['risk']) }} risk</span>
                    </label>
                @endforeach
                </fieldset>
            </section>

            <fieldset class="choice-group">
                <legend class="label">Autonomy</legend>
                <div class="choices">
                    @foreach($autonomy as $level => $info)
                        <label class="choice" wire:key="autonomy-{{ $level }}">
                            <input type="radio" wire:model.number="autonomyLevel" value="{{ $level }}">
                            <span><b>Level {{ $level }}: {{ $info['label'] }}</b><span>{{ $info['desc'] }}</span></span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        </section>
    @endif

    @if($step === 5 && $meta)
        @php $autonomyInfo = $autonomy[$autonomyLevel] ?? ['label' => '–', 'desc' => '']; @endphp
        <section class="plate" aria-labelledby="wizard-step">
            <div>
                <h2 id="wizard-step">A last look</h2>
                <p class="muted">Check the setup, then connect.</p>
            </div>

            <dl class="pairs wide">
                <div><dt>Platform</dt><dd>{{ $meta['label'] }} · {{ $connectionMode === 'quick' ? 'Quick connect' : 'Your own app' }}</dd></div>
                <div><dt>Goals</dt><dd>{{ collect($selectedGoals)->map(fn ($g) => $goals[$g]['label'] ?? $g)->join(', ') ?: 'None chosen' }}</dd></div>
                <div><dt>Work</dt><dd>{{ collect($enabledFeatures)->map(fn ($f) => $aiFeatures[$f]['label'] ?? $f)->join(', ') ?: 'None chosen' }}</dd></div>
                <div><dt>Autonomy</dt><dd>Level {{ $autonomyLevel }}: {{ $autonomyInfo['label'] }}. {{ $autonomyInfo['desc'] }}</dd></div>
            </dl>

            <p class="notice">Next you go to {{ $meta['short'] }} to allow access. Once you have, the agent starts work there with the settings above.</p>
        </section>
    @endif

    @if($step > 1)
        <div class="wizard-nav">
            <button type="button" class="btn" wire:click="prevStep">Back</button>
            @if($step < 5)
                <button type="button" class="btn primary" wire:click="nextStep">Continue</button>
            @else
                <button type="button" class="btn primary" wire:click="activate" wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="activate">Connect {{ $meta['short'] ?? '' }}</span>
                    <span wire:loading wire:target="activate">Connecting</span>
                </button>
            @endif
        </div>
    @endif
</x-sig.page>

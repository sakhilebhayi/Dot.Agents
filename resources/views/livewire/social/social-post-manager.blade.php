@php $statusTone = ['published' => 'clear', 'scheduled' => 'running', 'failed' => 'stop']; @endphp

<x-sig.page title="Social posts" sub="Write, approve and schedule posts for every connected channel. Nothing goes out until a person approves it.">
    <x-slot:actions>
        @if($this->pendingCount > 0)
            <span class="chip hold">{{ $this->pendingCount }} waiting for approval</span>
        @endif
        <button type="button" class="btn primary" wire:click="$toggle('showCompose')" aria-expanded="{{ $showCompose ? 'true' : 'false' }}">Write a post</button>
    </x-slot:actions>

    @if($showCompose)
        <section class="card gap-bottom" aria-labelledby="compose-title">
            <div class="card-head"><h2 id="compose-title">New post</h2></div>
            <div class="card-body">
                <label class="field">
                    <span>Kind of post</span>
                    <select class="select" wire:model="composingPostType">
                        <option value="post">Standard post</option>
                        <option value="reel">Reel or short video</option>
                        <option value="story">Story</option>
                        <option value="article">Article (LinkedIn)</option>
                        <option value="tweet">Post on X</option>
                    </select>
                </label>
                <label class="field">
                    <span>Text</span>
                    <textarea class="textarea" wire:model="composingContent" rows="4" @invalid('composingContent')></textarea>
                    <x-input-error for="composingContent" />
                </label>
                <label class="field">
                    <span>Publish at</span>
                    <input class="input" type="datetime-local" wire:model="composingScheduledAt" @invalid('composingScheduledAt', 'compose-when-hint')>
                    <small id="compose-when-hint">Optional. Leave empty to publish as soon as it is approved.</small>
                    <x-input-error for="composingScheduledAt" />
                </label>
                <div class="page-actions">
                    @writable
                        <button type="button" class="btn primary" wire:click="schedulePost" wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="schedulePost">Send for approval</span>
                            <span wire:loading wire:target="schedulePost">Sending</span>
                        </button>
                    @endwritable
                    <button type="button" class="btn quiet" wire:click="$set('showCompose', false)">Cancel</button>
                </div>
            </div>
        </section>
    @endif

    <div class="tabs" role="group" aria-label="Show">
        @foreach(['pending' => 'Waiting for approval', 'scheduled' => 'Scheduled', 'published' => 'Published', 'draft' => 'Drafts', 'all' => 'All'] as $val => $lbl)
            <button type="button" @class(['tab', 'active' => $filter === $val]) wire:click="$set('filter', '{{ $val }}')" aria-pressed="{{ $filter === $val ? 'true' : 'false' }}">{{ $lbl }}</button>
        @endforeach
    </div>

    <div class="grid posts">
        @forelse($this->posts as $post)
            <article @class(['card', 'is-held' => $post->approval_status === 'pending']) wire:key="post-{{ $post->id }}">
                <div class="card-head">
                    <div class="post-meta">
                        <span class="chip">{{ ucfirst($post->socialPage->socialAccount->platform ?? '–') }}</span>
                        <span class="chip {{ $statusTone[$post->status] ?? '' }}">{{ ucfirst($post->status) }}</span>
                        @if($post->approval_status === 'pending')
                            <span class="chip hold">Waiting for approval</span>
                        @endif
                    </div>
                    @if($post->agent_deployment_id)<span class="muted">Written by an agent</span>@endif
                </div>
                <div class="card-body">
                    <p class="post-text">{{ $post->content }}</p>
                    @if($post->scheduled_at)
                        <p class="hint">Scheduled for <time class="mono" datetime="{{ $post->scheduled_at->toIso8601String() }}">{{ $post->scheduled_at->format('j M Y H:i') }}</time></p>
                    @endif
                    @if($post->isPublished())
                        <dl class="post-counts">
                            <div><dt>Likes</dt><dd class="num">{{ number_format($post->like_count) }}</dd></div>
                            <div><dt>Comments</dt><dd class="num">{{ number_format($post->comment_count) }}</dd></div>
                            <div><dt>Shares</dt><dd class="num">{{ number_format($post->share_count) }}</dd></div>
                            <div><dt>Views</dt><dd class="num">{{ number_format($post->view_count) }}</dd></div>
                        </dl>
                    @endif
                </div>
                @if($post->isPendingApproval())
                    <div class="sheet-foot">
                        <button type="button" class="btn danger">Reject</button>
                        @writable
                            <button type="button" class="btn primary" wire:click="approvePost({{ $post->id }})" wire:loading.attr="disabled">Approve and schedule</button>
                        @endwritable
                    </div>
                @endif
            </article>
        @empty
            <div class="card empty"><b>No posts here</b>Write one, or put a social media agent on duty.</div>
        @endforelse
    </div>

    @if($this->posts->hasPages())
        <div class="gap-top">{{ $this->posts->links() }}</div>
    @endif
</x-sig.page>

<?php

namespace App\Livewire\Agents;

use App\Actions\Agents\StartAgentChatSessionAction;
use App\Actions\Agents\StartRunAction;
use App\DTOs\Agents\StartAgentChatSessionData;
use App\DTOs\Agents\StartRunData;
use App\Exceptions\RunRefused;
use App\Models\AgentDeployment;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\AgentSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class AgentChat extends Component
{
    public const SHOWN = 200;

    #[Locked]
    public int $deploymentId;

    /** Set only by initSession(), never by the browser: a chat belongs to the person who started it. */
    #[Locked]
    public ?int $sessionId = null;

    public string $message = '';

    public bool $isTyping = false;

    public bool $showTaskPanel = false;

    /**
     * The id of the AgentMessage most recently sent to the queue -- while
     * waiting, pollForReply() watches for any assistant message created
     * after this row.
     */
    #[Locked]
    public ?int $pendingMessageId = null;

    public bool $waitingForPerson = false;

    public function mount(int $deploymentId): void
    {
        $this->deploymentId = $deploymentId;
        $this->initSession();
    }

    #[Computed]
    public function deployment(): AgentDeployment
    {
        return AgentDeployment::with('agent')->findOrFail($this->deploymentId);
    }

    #[Computed]
    public function session(): ?AgentSession
    {
        if (! $this->sessionId) {
            return null;
        }

        $session = AgentSession::findOrFail($this->sessionId);
        Gate::authorize('view', $session);

        return $session;
    }

    #[Computed]
    public function chatMessages()
    {
        if (! $this->session()) {
            return collect();
        }

        // Polled while waiting, so only the latest SHOWN messages, oldest first; one more is read to know earlier ones exist.
        return AgentMessage::where('session_id', $this->sessionId)->orderByDesc('created_at')->orderByDesc('id')->limit(self::SHOWN + 1)->get()->reverse()->values();
    }

    public function sendMessage(): void
    {
        $this->validate(['message' => 'required|string|max:10000']);

        // Rate-limit: 20 messages/min per user, 200/min per org
        $rateLimitKey = 'chat-user:'.(Auth::id() ?? request()->ip());
        if (RateLimiter::tooManyAttempts('agent-chat:'.$rateLimitKey, 20)) {
            $this->dispatch('security-alert', message: 'Too many messages. Please wait before sending again.');

            return;
        }
        RateLimiter::hit('agent-chat:'.$rateLimitKey, 60);

        $deployment = $this->deployment;
        Gate::authorize('chat', $deployment);
        $session = $this->session() ?? abort(404);
        $userMessage = $this->message;
        $this->message = '';

        // Store user message via Action
        $chatAction = app(StartAgentChatSessionAction::class);
        $storedUserMessage = $chatAction->storeUserMessage($session, $userMessage);

        // The engine works in the background; pollForReply() picks up the reply, and a run that fails still leaves one.
        $this->pendingMessageId = $storedUserMessage->id;
        $this->isTyping = true;

        try {
            app(StartRunAction::class)->execute($deployment, new StartRunData(
                input: $userMessage,
                triggerType: 'chat',
                initiatedBy: Auth::id(),
                sessionId: $session->id,
            ));
        } catch (RunRefused $e) {
            $this->isTyping = false;
            $this->pendingMessageId = null;
            $this->dispatch('security-alert', message: $e->getMessage());
        }

        // Refresh messages
        unset($this->chatMessages);
    }

    /**
     * Polled from the chat view (see resources/views/livewire/agents/agent-chat.blade.php)
     * while isTyping is true. A no-op once the reply has arrived or there's
     * nothing pending, so it's cheap to leave the poll running.
     */
    public function pollForReply(): void
    {
        if (! $this->isTyping || ! $this->pendingMessageId || ! $this->sessionId) {
            return;
        }

        $hasReply = AgentMessage::where('session_id', $this->sessionId)
            ->where('id', '>', $this->pendingMessageId)
            ->where('role', 'assistant')
            ->exists();

        if ($hasReply) {
            $this->isTyping = false;
            $this->pendingMessageId = null;
            $this->waitingForPerson = false;
            unset($this->chatMessages);

            return;
        }

        $this->waitingForPerson = AgentRun::where('agent_session_id', $this->sessionId)->where('status', AgentRun::WAITING_APPROVAL)->exists();
    }

    public function newSession(): void
    {
        $this->sessionId = null;
        $this->initSession();
        unset($this->messages, $this->session);
    }

    private function initSession(): void
    {
        $deployment = AgentDeployment::findOrFail($this->deploymentId);
        $session = app(StartAgentChatSessionAction::class)->execute(
            $deployment,
            new StartAgentChatSessionData(
                userId: Auth::id(),
                agentDeploymentId: $deployment->id,
                organizationId: session('current_organization_id'),
            ),
        );

        $this->sessionId = $session->id;
    }

    public function endSession(): void
    {
        $session = $this->session();

        if ($session) {
            app(StartAgentChatSessionAction::class)->endSession($session);
        }

        $this->redirect(route('agents.deployments'));
    }

    public function render()
    {
        return view('livewire.agents.agent-chat');
    }
}

{!! $deploymentName !!} is waiting for your answer

{!! $deploymentName !!} has stopped at something it may not do without a person's yes. Nothing happens until you answer.

Agent: {!! $agentName !!}
Asking to: {!! $taskDescription !!}
@if($expiresAt)
{{ ($autoExpires ?? false) ? 'Expires' : 'Answer by' }}: {{ \Carbon\Carbon::parse($expiresAt)->format('j M Y, H:i') }}
@endif

Review and answer: {!! $reviewUrl !!}

@if($autoExpires ?? false)
If nobody answers before it expires, the agent is told no and carries on without doing it.
@else
The agent waits for your answer before it does this.
@endif
@include('emails.text._footer', ['reason' => 'You get this because you were asked to answer for this agent.'])

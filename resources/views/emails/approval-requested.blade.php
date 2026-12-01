@php($due = $expiresAt ? \Carbon\Carbon::parse($expiresAt)->format('j M Y, H:i') : null)
<x-mail.layout :title="$deploymentName.' is waiting for your answer'" :preheader="$taskDescription" tone="hold" reason="You get this because you were asked to answer for this agent.">
    <x-mail.text>{{ $deploymentName }} has stopped at something it may not do without a person's yes. Nothing happens until you answer.</x-mail.text>
    <x-mail.facts :rows="['Agent' => $agentName, 'Asking to' => $taskDescription, (($autoExpires ?? false) ? 'Expires' : 'Answer by') => $due]" />
    <x-mail.button :href="$reviewUrl">Review and answer</x-mail.button>
    @if($autoExpires ?? false)
        <x-mail.text muted>If nobody answers before it expires, the agent is told no and carries on without doing it.</x-mail.text>
    @else
        <x-mail.text muted>The agent waits for your answer before it does this.</x-mail.text>
    @endif
</x-mail.layout>

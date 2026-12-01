<x-mail.layout :title="'Welcome, '.$userName" :preheader="$orgName.' is set up on Dot.Agents.'" :reason="'You get this because you created '.$orgName.' on Dot.Agents.'">
    <x-mail.text>{{ $orgName }} is set up on Dot.Agents. You can hire your first agent now, give it the work you want off your desk, and decide what it may do alone and what it must bring to you first.</x-mail.text>
    <x-mail.text>Every run is recorded step by step, and anything you mark for approval waits for a person before it happens.</x-mail.text>
    <x-mail.button :href="$loginUrl">Open Dot.Agents</x-mail.button>
    <x-mail.text muted>Ready to start? <a href="{{ $firstAgentUrl }}" style="color:#17151E;text-decoration:underline;">Hire your first agent</a> or <a href="{{ $marketplaceUrl }}" style="color:#17151E;text-decoration:underline;">look through the marketplace</a>. Reply to this email if anything gets in your way.</x-mail.text>
</x-mail.layout>

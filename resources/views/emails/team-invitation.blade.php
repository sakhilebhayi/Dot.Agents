{{-- Jetstream's TeamInvitation renders this through markdown(), which also makes its plain-text part. Same frame as every other email. --}}
<x-mail.layout :title="'Join the team '.$invitation->team->name" :preheader="'You were invited to the team '.$invitation->team->name.' on Dot.Agents.'" reason="You get this because someone invited this address to a team. If you were not expecting it, ignore it: nothing happens unless you accept.">
    <x-mail.text>You were invited to join the team {{ $invitation->team->name }} on Dot.Agents.</x-mail.text>
    @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::registration()))
        <x-mail.text>No Dot.Agents account yet? <a href="{{ \App\Support\CentralSignIn::register(route('register')) }}" style="color:#17151E;text-decoration:underline;">Create one first</a>, then accept.</x-mail.text>
    @endif
    <x-mail.button :href="$acceptUrl">Accept the invitation</x-mail.button>
    <x-mail.text muted>The invitation expires after 7 days.</x-mail.text>
</x-mail.layout>

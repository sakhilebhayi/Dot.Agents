<x-mail.layout :title="$heading" :preheader="$intro" tone="stop" reason="Security notices are always sent, so that a change you did not make does not go unnoticed.">
    <x-mail.text>{{ $intro }}</x-mail.text>
    <x-mail.facts :rows="$facts" />
    <x-mail.button :href="$actionUrl">{{ $actionLabel }}</x-mail.button>
    <x-mail.text muted>If you did not expect this, act on it now and tell us at {{ config('legal.emails.security') }}. Nobody from Dot.Agents will ask for your password or a key.</x-mail.text>
</x-mail.layout>

<x-mail.layout :title="$heading" :preheader="$intro" :tone="$tone" :label="$tone === 'stop' ? 'Needs attention' : null" reason="You get this because you look after this agent or pay for this business.">
    <x-mail.text>{{ $intro }}</x-mail.text>
    <x-mail.facts :rows="$facts" />
    <x-mail.button :href="$actionUrl">{{ $actionLabel }}</x-mail.button>
    <x-mail.text muted>You will not get another email about this for at least an hour. The bell in Dot.Agents keeps the full list.</x-mail.text>
</x-mail.layout>

<x-mail.layout title="Your trial ends soon" :preheader="$trialEndsAt ? 'The trial for '.$orgName.' ends on '.$trialEndsAt.'.' : 'The trial for '.$orgName.' ends soon.'" :reason="'You get this because you look after billing for '.$orgName.'.'">
    <x-mail.text>The free trial for {{ $orgName }} {{ $trialEndsAt ? 'ends on '.$trialEndsAt : 'ends soon' }}. Choose a plan before then and your agents keep working without a break.</x-mail.text>
    <x-mail.text>Your agents, their run history, decision log and approval rules all stay as they are.</x-mail.text>
    <x-mail.button :href="$upgradeUrl">Choose a plan</x-mail.button>
    <x-mail.text muted>Questions about pricing: {{ config('legal.emails.sales') }}</x-mail.text>
</x-mail.layout>

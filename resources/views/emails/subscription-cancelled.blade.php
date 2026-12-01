<x-mail.layout title="Your subscription is cancelled" :preheader="'Data for '.$orgName.' is kept for 30 days.'" :reason="'You get this because you look after billing for '.$orgName.'.'">
    <x-mail.text>The Dot.Agents subscription for {{ $orgName }} is cancelled. Its agents are paused, and the business's data is kept for 30 days.</x-mail.text>
    <x-mail.text>Choose a plan within those 30 days and everything is where you left it.</x-mail.text>
    <x-mail.button :href="$reactivateUrl">Choose a plan</x-mail.button>
    <x-mail.text muted>If you have a moment, tell us why at {{ config('legal.emails.feedback') }}. It helps.</x-mail.text>
</x-mail.layout>

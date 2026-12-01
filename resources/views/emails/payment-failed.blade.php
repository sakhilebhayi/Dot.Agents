<x-mail.layout title="Your payment did not go through" :preheader="'Update the payment details for '.$orgName.' to keep its agents working.'" tone="stop" label="Payment failed" :reason="'You get this because you pay for '.$orgName.' on Dot.Agents.'">
    <x-mail.text>We could not take the latest payment for {{ $orgName }}'s Dot.Agents subscription. This usually means a card expired, reached its limit, or the bank declined the charge.</x-mail.text>
    <x-mail.text>Please update the payment details. Agents may be paused if the payment is still open after 7 days.</x-mail.text>
    <x-mail.button :href="$billingUrl">Update payment details</x-mail.button>
    <x-mail.text muted>If you think this is a mistake, write to {{ config('legal.emails.billing') }}.</x-mail.text>
</x-mail.layout>

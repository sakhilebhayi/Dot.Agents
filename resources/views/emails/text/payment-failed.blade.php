Your payment did not go through

We could not take the latest payment for {!! $orgName !!}'s Dot.Agents subscription. This usually means a card expired, reached its limit, or the bank declined the charge.

Please update the payment details. Agents may be paused if the payment is still open after 7 days.

Update payment details: {!! $billingUrl !!}

If you think this is a mistake, write to {!! config('legal.emails.billing') !!}.
@include('emails.text._footer', ['reason' => 'You get this because you pay for '.$orgName.' on Dot.Agents.'])

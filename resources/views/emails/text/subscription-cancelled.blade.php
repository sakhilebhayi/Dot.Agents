Your subscription is cancelled

The Dot.Agents subscription for {!! $orgName !!} is cancelled. Its agents are paused, and the business's data is kept for 30 days.

Choose a plan within those 30 days and everything is where you left it.

Choose a plan: {!! $reactivateUrl !!}

If you have a moment, tell us why at {!! config('legal.emails.feedback') !!}. It helps.
@include('emails.text._footer', ['reason' => 'You get this because you look after billing for '.$orgName.'.'])

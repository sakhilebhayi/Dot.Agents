Join {!! $businessName !!} on Dot.Agents

{!! $invitedBy !!} invited you to join {!! $businessName !!} on Dot.Agents as {!! strtolower($roleLabel) !!}.

Open your invitation: {!! $link !!}

The link works for {{ $days }} days, and only with the account that uses this email address.
@include('emails.text._footer', ['reason' => 'You get this because '.$invitedBy.' entered this address. If you do not know them, ignore it and nothing happens.'])

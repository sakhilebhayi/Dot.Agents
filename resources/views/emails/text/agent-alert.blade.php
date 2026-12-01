{!! $heading !!}

{!! $intro !!}

@foreach($facts as $label => $value)
@continue($value === null || $value === '')
{!! $label !!}: {!! $value !!}
@endforeach

{!! $actionLabel !!}: {!! $actionUrl !!}

You will not get another email about this for at least an hour. The bell in Dot.Agents keeps the full list.
@include('emails.text._footer', ['reason' => 'You get this because you look after this agent or pay for this business.'])

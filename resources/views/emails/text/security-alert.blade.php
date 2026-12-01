{!! $heading !!}

{!! $intro !!}

@foreach($facts as $label => $value)
@continue($value === null || $value === '')
{!! $label !!}: {!! $value !!}
@endforeach

{!! $actionLabel !!}: {!! $actionUrl !!}

If you did not expect this, act on it now and tell us at {!! config('legal.emails.security') !!}. Nobody from Dot.Agents will ask for your password or a key.
@include('emails.text._footer', ['reason' => 'Security notices are always sent, so that a change you did not make does not go unnoticed.'])

Invoice {!! $invoiceNumber !!}

Thank you. Here is the invoice for {!! $orgName !!}.

@foreach($lineItems as $item)
{!! $item['description'] ?? 'Service' !!}: {{ strtoupper($currency) }} {{ number_format(($item['amount'] ?? 0) / 100, 2) }}
@endforeach
@if($billingPeriod)
Billing period: {!! $billingPeriod !!}
@endif
@if($dueDate)
Due: {{ \Carbon\Carbon::parse($dueDate)->format('j M Y') }}
@endif
Total: {{ $currency }} {{ $amount }}

Open billing: {!! $invoiceUrl !!}

Questions about this invoice: {!! config('legal.emails.billing') !!}
@include('emails.text._footer', ['reason' => 'You get this because you pay for '.$orgName.' on Dot.Agents.'])

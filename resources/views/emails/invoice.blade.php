@php
    $rows = [];
    foreach ($lineItems as $item) { $rows[$item['description'] ?? 'Service'] = strtoupper($currency).' '.number_format(($item['amount'] ?? 0) / 100, 2); }
    $rows['Billing period'] = $billingPeriod ?: null;
    $rows['Due'] = $dueDate ? \Carbon\Carbon::parse($dueDate)->format('j M Y') : null;
    $rows['Total'] = $currency.' '.$amount;
@endphp
<x-mail.layout :title="'Invoice '.$invoiceNumber" :preheader="'Total '.$currency.' '.$amount.' for '.$orgName.'.'" :reason="'You get this because you pay for '.$orgName.' on Dot.Agents.'">
    <x-mail.text>Thank you. Here is the invoice for {{ $orgName }}.</x-mail.text>
    <x-mail.facts :rows="$rows" />
    <x-mail.button :href="$invoiceUrl">Open billing</x-mail.button>
    <x-mail.text muted>Questions about this invoice: {{ config('legal.emails.billing') }}</x-mail.text>
</x-mail.layout>

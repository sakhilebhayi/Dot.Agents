{{-- The one action in an email: the product's primary button (gold, dark ink), bulletproof table markup. --}}
@props(['href'])
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 20px 0;"><tr>
<td style="background-color:#F0C23A;border-radius:6px;">
<a href="{{ $href }}" style="display:inline-block;padding:11px 20px;font-family:Roboto, 'Helvetica Neue', Arial, sans-serif;font-size:15px;line-height:20px;font-weight:600;color:#1A1400;text-decoration:none;border-radius:6px;">{{ $slot }}</a>
</td></tr></table>

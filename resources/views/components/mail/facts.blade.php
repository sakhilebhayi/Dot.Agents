{{-- Label and value rows, the email form of the app's fact lists. Figures are set in the monospace so they stack. --}}
@props(['rows' => []])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:4px 0 20px 0;border-top:1px solid #ECECF0;">
@foreach($rows as $label => $value)
@continue($value === null || $value === '')
<tr>
<td valign="top" style="padding:10px 12px 10px 0;border-bottom:1px solid #ECECF0;font-family:Roboto, 'Helvetica Neue', Arial, sans-serif;font-size:14px;line-height:20px;color:#5D5A69;width:38%;">{{ $label }}</td>
<td valign="top" style="padding:10px 0;border-bottom:1px solid #ECECF0;font-family:Roboto, 'Helvetica Neue', Arial, sans-serif;font-size:14px;line-height:20px;color:#17151E;">{{ $value }}</td>
</tr>
@endforeach
</table>

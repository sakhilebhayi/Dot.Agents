{{-- A paragraph of body copy in the email frame. `muted` for the quieter, secondary lines (still 6:1 on white). --}}
@props(['muted' => false])
<p style="margin:0 0 16px 0;font-family:Roboto, 'Helvetica Neue', Arial, sans-serif;font-size:15px;line-height:23px;color:{{ $muted ? '#5D5A69' : '#17151E' }};">{{ $slot }}</p>

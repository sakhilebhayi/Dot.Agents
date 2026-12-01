{{--
  <x-mail.layout>: the one HTML email frame for Dot.Agents (EA-4, E-07). Table-based with inline styles, because mail
  clients drop <style> and flexbox. Light ground on purpose: it is the Signal Box light theme, which survives the
  inversions dark-mode clients apply. The mark is a lamp plus the wordmark set as text, never an image or an emoji.

  Props
    title      the heading (also the <title>)
    preheader  the line inbox lists show after the subject
    tone       the lamp: 'brand' (default, gold, no label), 'hold' (gold, "Waiting for you": something is held for this
               person), 'stop' (red, "Security notice" or the given label: security and failures)
    label      overrides the words beside the lamp
    reason     why this person got the email, in the footer
  Slots
    default    the body; use <x-mail.text>, <x-mail.facts>, <x-mail.button>
--}}
@props(['title', 'preheader' => '', 'tone' => 'brand', 'label' => null, 'reason' => null])
@php
    $lamp = $tone === 'stop' ? '#C7354D' : '#F0C23A';
    $label ??= ['stop' => 'Security notice', 'hold' => 'Waiting for you'][$tone] ?? null;
    $font = "Roboto, 'Helvetica Neue', Arial, sans-serif";
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="light only">
<meta name="supported-color-schemes" content="light">
<title>{{ $title }}</title>
</head>
<body style="margin:0;padding:0;background-color:#F4F3F6;-webkit-text-size-adjust:100%;">
@if($preheader !== '')
<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:#F4F3F6;">{{ $preheader }}</div>
@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#F4F3F6;">
<tr><td align="center" style="padding:32px 16px;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;">
    <tr><td style="padding:0 4px 16px 4px;font-family:{{ $font }};">
      <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
        <td width="10" valign="middle" style="width:10px;"><div style="width:10px;height:10px;background-color:{{ $lamp }};border-radius:5px;font-size:0;line-height:0;">&nbsp;</div></td>
        <td style="padding-left:10px;font-family:{{ $font }};font-size:15px;line-height:20px;font-weight:600;color:#17151E;letter-spacing:0.01em;">Dot.Agents</td>
        @if($label)
        <td style="padding-left:12px;font-family:{{ $font }};font-size:13px;line-height:20px;color:#5D5A69;">{{ $label }}</td>
        @endif
      </tr></table>
    </td></tr>
    <tr><td style="background-color:#FFFFFF;border:1px solid #DEDDE4;border-radius:6px;padding:28px 24px 24px 24px;font-family:{{ $font }};">
      <h1 style="margin:0 0 16px 0;font-family:{{ $font }};font-size:22px;line-height:28px;font-weight:600;color:#17151E;">{{ $title }}</h1>
      {{ $slot }}
    </td></tr>
    <tr><td style="padding:20px 4px 0 4px;font-family:{{ $font }};font-size:13px;line-height:20px;color:#5D5A69;">
      @if($reason)<p style="margin:0 0 8px 0;">{{ $reason }}</p>@endif
      <p style="margin:0;">Dot.Agents by {{ config('legal.operator') }}. Questions: <a href="mailto:{{ config('legal.emails.support') }}" style="color:#17151E;text-decoration:underline;">{{ config('legal.emails.support') }}</a></p>
    </td></tr>
  </table>
</td></tr>
</table>
</body>
</html>

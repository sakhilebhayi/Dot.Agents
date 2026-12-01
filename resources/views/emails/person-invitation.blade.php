<x-mail.layout :title="'Join '.$businessName.' on Dot.Agents'" :preheader="$invitedBy.' invited you as '.strtolower($roleLabel).'.'" :reason="'You get this because '.$invitedBy.' entered this address. If you do not know them, ignore it and nothing happens.'">
    <x-mail.text>{{ $invitedBy }} invited you to join {{ $businessName }} on Dot.Agents as {{ strtolower($roleLabel) }}.</x-mail.text>
    <x-mail.button :href="$link">Open your invitation</x-mail.button>
    <x-mail.text muted>The link works for {{ $days }} days, and only with the account that uses this email address.</x-mail.text>
</x-mail.layout>

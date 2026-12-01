{{-- <x-layouts.platform> is the same shell as <x-app-layout>: one source, resources/views/layouts/platform.blade.php (EA-6, U-05).
     A plain include rather than the old symlink, so a deploy that copies files can never split the two. @include hands the shell this
     component's $slot, $header and $title. --}}
@include('layouts.platform')

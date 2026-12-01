@props(['disabled' => false, 'error' => null])

{{-- Pass error="key" to tie the field to <x-input-error for="key"> (EA-6, A-01). --}}
@php($field = $error ? \App\Support\FieldError::attributes($errors ?? null, $error, $attributes->get('aria-describedby')) : [])
<input {{ $disabled ? 'disabled' : '' }} {!! $attributes->except(array_keys($field))->merge(['class' => 'input'] + $field) !!}>

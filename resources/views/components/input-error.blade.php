@props(['for'])

{{-- The one error pattern (EA-6, A-01): the message has a stable id that the invalid field points at with aria-describedby. A slot replaces the validator's wording. --}}
@error($for)
    <p {{ $attributes->merge(['class' => 'error', 'id' => \App\Support\FieldError::id($for)]) }} role="alert">{{ $slot->isEmpty() ? $message : $slot }}</p>
@enderror

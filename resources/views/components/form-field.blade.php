@props([
    'id',
    'label',
    'required' => false,
    'helper' => null,
    'error' => null,
])

@php
$helperId = $helper ? "{$id}-help" : null;
$errorId = $error ? "{$id}-error" : null;
@endphp

<div
    {{ $attributes->class(['field-group']) }}
    @if ($helperId || $errorId) data-describedby="{{ implode(' ', array_filter([$helperId, $errorId])) }}" @endif
>
    <label for="{{ $id }}" class="form-label">
        {{ $label }}
        @if ($required)
            <span class="font-normal text-ink-muted">(required)</span>
        @endif
    </label>

    @if ($helper)
        <p id="{{ $helperId }}" class="form-help">{{ $helper }}</p>
    @endif

    {{ $slot }}

    @if ($error)
        <p id="{{ $errorId }}" class="form-error" aria-live="polite">{{ $error }}</p>
    @endif
</div>

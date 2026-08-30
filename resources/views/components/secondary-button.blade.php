@props([
    'disabled' => false,
    'loading' => false,
    'loadingText' => null,
])

@php
$isUnavailable = (bool) $disabled || (bool) $loading;
$resolvedLoadingText = $loadingText ?: 'Working…';
@endphp

<button
    {{ $attributes->class(['btn-secondary'])->merge(['type' => 'button']) }}
    @disabled($isUnavailable)
    @if ($loading) aria-busy="true" @endif
>
    <span class="grid items-center">
        <span class="inline-flex items-center justify-center gap-2 [grid-area:1/1]" @if ($loading) aria-hidden="true" style="visibility: hidden;" @endif>
            {{ $slot }}
        </span>
        @if ($loading)
            <span class="[grid-area:1/1]">{{ $resolvedLoadingText }}</span>
        @endif
    </span>
</button>

@props([
    'variant' => 'primary',
    'size' => 'md',
    'type' => 'button',
    'href' => null,
    'disabled' => false,
    'loading' => false,
    'loadingText' => null,
])

@php
$isUnavailable = (bool) $disabled || (bool) $loading;
$resolvedLoadingText = $loadingText ?: 'Working…';

$variantClasses = match ($variant) {
    'secondary' => 'btn-secondary',
    'danger' => 'btn-danger',
    'ghost' => 'btn-ghost',
    'success' => 'btn-primary',
    default => 'btn-primary',
};

$sizeClasses = match ($size) {
    'sm' => 'px-3',
    'lg' => 'min-h-12 px-5 text-app-body',
    default => '',
};

$classes = trim("$variantClasses $sizeClasses");
@endphp

@if ($href)
    <a
        @unless ($isUnavailable) href="{{ $href }}" @endunless
        @if ($isUnavailable) role="link" aria-disabled="true" tabindex="-1" @endif
        @if ($loading) aria-busy="true" @endif
        {{ $attributes->class([$classes, 'pointer-events-none' => $isUnavailable]) }}
    >
        <span class="grid items-center">
            <span class="inline-flex items-center justify-center gap-2 [grid-area:1/1]" @if ($loading) aria-hidden="true" style="visibility: hidden;" @endif>
                {{ $slot }}
            </span>
            @if ($loading)
                <span class="[grid-area:1/1]">{{ $resolvedLoadingText }}</span>
            @endif
        </span>
    </a>
@else
    <button
        {{ $attributes->class([$classes])->merge(['type' => $type]) }}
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
@endif

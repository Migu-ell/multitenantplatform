@props([
    'variant' => 'primary',
    'size' => 'md',
    'type' => 'button',
    'href' => null,
    'disabled' => false,
])

@php
$baseClasses = 'btn';

$variantClasses = match($variant) {
    'primary', 'success' => 'btn-primary',
    'secondary' => 'btn-secondary',
    'danger' => 'btn-danger',
    'ghost' => 'btn-ghost',
    default => 'btn-primary',
};

$sizeClasses = match($size) {
    'sm' => 'px-3 py-2 text-sm',
    'md' => 'px-4 py-2.5 text-sm',
    'lg' => 'px-5 py-3 text-base',
    default => 'px-4 py-2.5 text-sm',
};

$classes = "$baseClasses $variantClasses $sizeClasses";
@endphp

@if ($href)
    <a @if ($disabled) aria-disabled="true" tabindex="-1" @else href="{{ $href }}" @endif {{ $attributes->class([$classes]) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" @if($disabled) disabled @endif {{ $attributes->class([$classes]) }}>
        {{ $slot }}
    </button>
@endif

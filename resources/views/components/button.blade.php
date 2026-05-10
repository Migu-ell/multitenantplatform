@props([
    'variant' => 'primary', // primary, secondary, danger, success
    'size' => 'md', // sm, md, lg
    'type' => 'button',
    'href' => null,
    'disabled' => false,
])

@php
$baseClasses = 'font-semibold rounded transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-offset-2 inline-flex items-center justify-center gap-2';

$variantClasses = match($variant) {
    'primary' => 'bg-green-600 text-white hover:bg-green-700 focus:ring-green-500',
    'secondary' => 'bg-gray-200 text-gray-900 hover:bg-gray-300 focus:ring-gray-400',
    'danger' => 'bg-red-600 text-white hover:bg-red-700 focus:ring-red-500',
    'success' => 'bg-green-500 text-white hover:bg-green-600 focus:ring-green-400',
    default => 'bg-green-600 text-white hover:bg-green-700 focus:ring-green-500',
};

$sizeClasses = match($size) {
    'sm' => 'px-3 py-1 text-sm',
    'md' => 'px-4 py-2 text-base',
    'lg' => 'px-6 py-3 text-lg',
    default => 'px-4 py-2 text-base',
};

$classes = "$baseClasses $variantClasses $sizeClasses";

if ($disabled) {
    $classes .= ' opacity-50 cursor-not-allowed';
}
@endphp

@if ($href)
    <a href="{{ $href }}" class="{{ $classes }}" {{ $attributes }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" @if($disabled) disabled @endif class="{{ $classes }}" {{ $attributes }}>
        {{ $slot }}
    </button>
@endif

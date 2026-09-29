@props([
    'variant' => 'primary',
    'size' => 'md',
    'type' => 'button',
    'href' => null,
    'disabled' => false,
])

@php
$baseClasses = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl font-semibold transition duration-200 focus:outline-none focus:ring-4 disabled:cursor-not-allowed disabled:opacity-50';

$variantClasses = match($variant) {
    'primary' => 'bg-gradient-to-b from-emerald-500 to-emerald-600 text-white shadow-sm shadow-emerald-900/10 hover:from-emerald-600 hover:to-emerald-700 focus:ring-emerald-600/20',
    'secondary' => 'border border-slate-200 bg-white text-slate-700 shadow-sm shadow-slate-200/50 hover:border-slate-300 hover:bg-slate-50 focus:ring-slate-300/40',
    'danger' => 'bg-red-600 text-white shadow-sm hover:bg-red-700 focus:ring-red-600/20',
    'ghost' => 'bg-transparent text-slate-600 hover:bg-slate-100 hover:text-slate-950 focus:ring-slate-300/40',
    'success' => 'bg-gradient-to-b from-emerald-500 to-emerald-600 text-white shadow-sm shadow-emerald-900/10 hover:from-emerald-600 hover:to-emerald-700 focus:ring-emerald-600/20',
    default => 'bg-gradient-to-b from-emerald-500 to-emerald-600 text-white shadow-sm shadow-emerald-900/10 hover:from-emerald-600 hover:to-emerald-700 focus:ring-emerald-600/20',
};

$sizeClasses = match($size) {
    'sm' => 'px-3 py-1.5 text-xs',
    'md' => 'px-4 py-2.5 text-sm',
    'lg' => 'px-5 py-3 text-base',
    default => 'px-4 py-2.5 text-sm',
};

$classes = "$baseClasses $variantClasses $sizeClasses";
@endphp

@if ($href)
    <a href="{{ $href }}" {{ $attributes->class([$classes]) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" @if($disabled) disabled @endif {{ $attributes->class([$classes]) }}>
        {{ $slot }}
    </button>
@endif

@props([
    'icon' => null,
    'label' => '',
    'value' => '',
    'color' => 'blue',
])

@php
$colorClasses = match($color) {
    'green', 'success' => 'bg-emerald-50 text-emerald-700 ring-emerald-100',
    'blue' => 'bg-cyan-50 text-cyan-700 ring-cyan-100',
    'yellow', 'warning' => 'bg-amber-50 text-amber-700 ring-amber-100',
    'red', 'danger' => 'bg-red-50 text-red-700 ring-red-100',
    'purple' => 'bg-violet-50 text-violet-700 ring-violet-100',
    'slate' => 'bg-slate-100 text-slate-700 ring-slate-200',
    default => 'bg-cyan-50 text-cyan-700 ring-cyan-100',
};
@endphp

<x-card class="group flex items-start gap-4 transition hover:-translate-y-0.5 hover:shadow-md">
    @if ($icon)
        <div class="{{ $colorClasses }} rounded-xl p-3 ring-1">
            {!! $icon !!}
        </div>
    @endif

    <div class="min-w-0 flex-1">
        <p class="text-sm font-medium text-slate-500">{{ $label }}</p>
        <p class="mt-1 text-3xl font-semibold tracking-tight text-slate-950">{{ $value }}</p>
    </div>
</x-card>

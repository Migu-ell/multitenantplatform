@props([
    'icon' => null,
    'label' => '',
    'value' => '',
    'color' => 'green', // green, blue, yellow, red, purple
])

@php
$colorClasses = match($color) {
    'green' => 'bg-green-50 text-green-600',
    'blue' => 'bg-blue-50 text-blue-600',
    'yellow' => 'bg-yellow-50 text-yellow-600',
    'red' => 'bg-red-50 text-red-600',
    'purple' => 'bg-purple-50 text-purple-600',
    default => 'bg-green-50 text-green-600',
};

$iconBgClasses = match($color) {
    'green' => 'bg-green-100',
    'blue' => 'bg-blue-100',
    'yellow' => 'bg-yellow-100',
    'red' => 'bg-red-100',
    'purple' => 'bg-purple-100',
    default => 'bg-green-100',
};
@endphp

<x-card class="flex items-start gap-4">
    @if ($icon)
        <div class="{{ $colorClasses }} {{ $iconBgClasses }} rounded-lg p-3">
            {!! $icon !!}
        </div>
    @endif
    
    <div class="flex-1">
        <p class="text-sm text-gray-600 font-medium">{{ $label }}</p>
        <p class="text-3xl font-bold text-gray-900 mt-1">{{ $value }}</p>
    </div>
</x-card>

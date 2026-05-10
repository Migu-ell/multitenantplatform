@props([
    'title' => null,
    'footer' => false,
])

<div {{ $attributes->merge(['class' => 'bg-white rounded-lg shadow border border-gray-200 overflow-hidden']) }}>
    @if ($title)
        <div class="px-6 py-4 border-b border-gray-200 bg-gray-50">
            <h3 class="text-lg font-semibold text-gray-900">{{ $title }}</h3>
        </div>
    @endif
    
    <div class="p-6">
        {{ $slot }}
    </div>
    
    @if ($footer)
        <div class="px-6 py-4 border-t border-gray-200 bg-gray-50 flex justify-end gap-3">
            {{ $footer }}
        </div>
    @endif
</div>

@props(['id', 'label' => 'Details'])

<div class="workspace-mobile-help" x-data="{ expanded: false }" :data-open="expanded.toString()">
    <button type="button" class="workspace-mobile-help-trigger" :aria-expanded="expanded.toString()" aria-controls="{{ $id }}" @click="expanded = !expanded">
        {{ $label }} <x-lucide name="chevron-right" class="h-4 w-4" aria-hidden="true" />
    </button>
    <div id="{{ $id }}" class="workspace-mobile-help-copy">{{ $slot }}</div>
</div>

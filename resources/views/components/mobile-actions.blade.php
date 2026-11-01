@props(['id'])

<div class="workspace-secondary-actions" x-data="{ expanded: false }" :data-open="expanded.toString()"
     @click.outside="expanded = false" @resize.window.debounce="if (window.innerWidth >= 1024) expanded = false"
     @keydown.escape="if (expanded && window.innerWidth < 1024) { $event.preventDefault(); $event.stopPropagation(); expanded = false; $refs.trigger.focus(); }">
    <button type="button" x-ref="trigger" class="workspace-mobile-action-trigger" aria-label="More actions" title="More actions"
            aria-controls="{{ $id }}" :aria-expanded="expanded.toString()"
            @click="expanded = !expanded; if (expanded) $nextTick(() => $refs.actions.querySelector('a, button')?.focus())">
        <x-lucide name="ellipsis" class="h-5 w-5" aria-hidden="true" />
    </button>
    <div id="{{ $id }}" x-ref="actions" class="workspace-secondary-actions-list" @click="if ($event.target.closest('a, button')) expanded = false">
        {{ $slot }}
    </div>
</div>

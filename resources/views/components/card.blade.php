@props([
    'title' => null,
    'footer' => false,
])

<div {{ $attributes->class(['rounded-surface border border-divider bg-surface']) }}>
    @if ($title)
        <div class="border-b border-divider px-4 py-4 sm:px-5">
            <h3 class="text-app-title text-ink">{{ $title }}</h3>
        </div>
    @endif

    <div class="p-4 sm:p-5">
        {{ $slot }}
    </div>

    @if ($footer)
        <div class="flex flex-wrap items-center justify-end gap-3 border-t border-divider bg-surface-subtle px-4 py-4 sm:px-5">
            {{ $footer }}
        </div>
    @endif
</div>

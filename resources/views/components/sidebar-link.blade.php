@props([
    'href',
    'active' => false,
    'icon',
])

@php
    $classes = $active
        ? 'bg-sidebar-active text-white'
        : 'text-sidebar-muted hover:bg-sidebar-active/70 hover:text-white';
@endphp

<a
    href="{{ $href }}"
    @if ($active) aria-current="page" @endif
    @click="if (!desktop) closeNavigation(false)"
    {{ $attributes->class([
        'group flex min-h-control items-center gap-3 rounded-control px-3 text-app-label transition duration-state focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus',
        $classes,
    ]) }}
>
    <x-lucide
        :name="$icon"
        class="{{ $active ? 'text-white' : 'text-sidebar-muted group-hover:text-white' }} h-5 w-5 shrink-0 transition duration-state"
    />
    <span class="min-w-0 truncate">{{ $slot }}</span>
</a>

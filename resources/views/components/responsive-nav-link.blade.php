@props(['active'])

@php
$classes = ($active ?? false)
            ? 'flex min-h-control w-full items-center rounded-control bg-primary-soft px-3 text-start text-app-label text-primary transition duration-state focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus'
            : 'flex min-h-control w-full items-center rounded-control px-3 text-start text-app-label text-ink-muted transition duration-state hover:bg-surface-subtle hover:text-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus';
@endphp

<a {{ $attributes->merge(['class' => $classes]) }}>
    {{ $slot }}
</a>

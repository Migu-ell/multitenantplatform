@props(['active'])

@php
$classes = ($active ?? false)
            ? 'inline-flex min-h-control items-center border-b-2 border-primary px-3 text-app-label text-ink transition duration-state focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-focus'
            : 'inline-flex min-h-control items-center border-b-2 border-transparent px-3 text-app-label text-ink-muted transition duration-state hover:border-control-boundary hover:text-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-focus';
@endphp

<a {{ $attributes->merge(['class' => $classes]) }}>
    {{ $slot }}
</a>

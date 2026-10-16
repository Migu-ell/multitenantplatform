@props([
    'linkClass' => '',
])

@php($centralUrl = rtrim(config('app.url'), '/'))

<nav {{ $attributes->merge(['aria-label' => 'Legal policies', 'class' => 'flex flex-wrap items-center gap-x-5 gap-y-2']) }}>
    <a href="{{ $centralUrl }}/terms" class="{{ $linkClass }}">Terms and Conditions</a>
    <a href="{{ $centralUrl }}/privacy" class="{{ $linkClass }}">Privacy Notice</a>
</nav>

@props([
    'linkClass' => '',
])

<nav {{ $attributes->merge(['aria-label' => 'Legal policies', 'class' => 'flex flex-wrap items-center gap-x-5 gap-y-2']) }}>
    <a href="/terms" class="{{ $linkClass }}">Terms and Conditions</a>
    <a href="/privacy" class="{{ $linkClass }}">Privacy Notice</a>
</nav>

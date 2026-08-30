@props([
    'value' => null,
    'required' => false,
])

<label {{ $attributes->class(['form-label']) }}>
    {{ $value ?? $slot }}
    @if ($required)
        <span class="font-normal text-ink-muted">(required)</span>
    @endif
</label>

@props([
    'icon' => null,
    'label' => '',
    'value' => '',
    'color' => 'blue',
])

@php
$colorClasses = match ($color) {
    'green', 'success' => 'bg-success-soft text-success',
    'blue', 'info' => 'bg-info-soft text-info',
    'yellow', 'warning' => 'bg-warning-soft text-warning',
    'red', 'danger' => 'bg-danger-soft text-danger',
    default => 'bg-surface-strong text-ink-muted',
};
@endphp

<x-card {{ $attributes }}>
    <dl class="flex min-w-0 items-start gap-3">
        @if ($icon)
            <div class="{{ $colorClasses }} flex h-11 w-11 shrink-0 items-center justify-center rounded-control" aria-hidden="true">
                {!! $icon !!}
            </div>
        @endif

        <div class="min-w-0 flex-1">
            <dt class="text-app-body-sm text-ink-muted">{{ $label }}</dt>
            <dd class="data-value mt-1 text-app-headline text-ink">{{ $value }}</dd>
        </div>
    </dl>
</x-card>

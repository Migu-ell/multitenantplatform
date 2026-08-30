@props([
    'messages' => null,
    'for' => null,
])

@if ($messages)
    @php
    $resolvedField = $for;

    if (! $resolvedField) {
        foreach ($errors->getBags() as $errorBag) {
            foreach ($errorBag->messages() as $field => $fieldMessages) {
                if (array_values((array) $fieldMessages) === array_values((array) $messages)) {
                    $resolvedField = $field;
                    break 2;
                }
            }
        }
    }

    $safeField = $resolvedField
        ? preg_replace('/[^A-Za-z0-9\-_:.]/', '-', (string) $resolvedField)
        : null;
    $errorId = (string) $attributes->get('id', $safeField ? "{$safeField}-error" : 'field-error-'.\Illuminate\Support\Str::uuid());
    @endphp

    <ul
        id="{{ $errorId }}"
        aria-live="polite"
        {{ $attributes->except('id')->class(['space-y-1 text-app-body-sm font-medium text-danger']) }}
    >
        @foreach ((array) $messages as $message)
            <li>{{ $message }}</li>
        @endforeach
    </ul>
@endif

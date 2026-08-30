@props([
    'label' => null,
    'name' => '',
    'value' => '',
    'options' => [],
    'placeholder' => 'Select an option',
    'required' => false,
    'error' => null,
    'helper' => null,
])

@php
$safeName = preg_replace('/[^A-Za-z0-9\-_:.]/', '-', (string) $name);
$fieldId = (string) $attributes->get('id', $safeName ?: 'field-'.\Illuminate\Support\Str::uuid());
$resolvedLabel = $label ?: \Illuminate\Support\Str::headline((string) $name);
$bagError = $name !== '' && $errors->has($name) ? $errors->first($name) : null;
$errorMessage = $error ?: $bagError;
$hasError = filled($errorMessage) || $attributes->get('aria-invalid') === 'true';
$helperId = $helper ? "{$fieldId}-help" : null;
$errorId = $errorMessage ? "{$fieldId}-error" : null;
$describedBy = implode(' ', array_filter([
    $attributes->get('aria-describedby'),
    $helperId,
    $errorId,
]));
$selectedValue = old($name, $value);
@endphp

<div class="field-group mb-4">
    <label for="{{ $fieldId }}" class="form-label">
        {{ $resolvedLabel }}
        @if ($required)
            <span class="font-normal text-ink-muted">(required)</span>
        @endif
    </label>

    @if ($helper)
        <p id="{{ $helperId }}" class="form-help">{{ $helper }}</p>
    @endif

    <select
        id="{{ $fieldId }}"
        name="{{ $name }}"
        @required($required)
        @if ($hasError) aria-invalid="true" @endif
        @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
        {{ $attributes
            ->except(['id', 'aria-describedby', 'aria-invalid'])
            ->class(['form-control w-full']) }}
    >
        <option value="" @disabled($required) @selected((string) $selectedValue === '')>{{ $placeholder }}</option>
        @foreach ($options as $key => $optionLabel)
            <option value="{{ $key }}" @selected((string) $selectedValue === (string) $key)>
                {{ $optionLabel }}
            </option>
        @endforeach
    </select>

    @if ($errorMessage)
        <p id="{{ $errorId }}" class="form-error" aria-live="polite">{{ $errorMessage }}</p>
    @endif
</div>

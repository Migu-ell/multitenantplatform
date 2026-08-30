@props([
    'label' => null,
    'type' => 'text',
    'name' => '',
    'value' => '',
    'placeholder' => '',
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
$autocomplete = $attributes->get('autocomplete', match ($type) {
    'email' => 'email',
    'tel' => 'tel',
    default => null,
});
$telInputMode = $attributes->get('inputmode', 'numeric');
$telPattern = $attributes->get('pattern', '09[0-9]{9}');
$telMinLength = $attributes->get('minlength', '11');
$telMaxLength = $attributes->get('maxlength', '11');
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

    <input
        type="{{ $type }}"
        id="{{ $fieldId }}"
        name="{{ $name }}"
        value="{{ old($name, $value) }}"
        placeholder="{{ $placeholder }}"
        @required($required)
        @if ($autocomplete) autocomplete="{{ $autocomplete }}" @endif
        @if ($type === 'tel')
            inputmode="{{ $telInputMode }}"
            pattern="{{ $telPattern }}"
            minlength="{{ $telMinLength }}"
            maxlength="{{ $telMaxLength }}"
        @endif
        @if ($hasError) aria-invalid="true" @endif
        @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
        {{ $attributes
            ->except(['id', 'aria-describedby', 'aria-invalid', 'autocomplete', 'inputmode', 'pattern', 'minlength', 'maxlength'])
            ->class(['form-control w-full placeholder:text-ink-muted']) }}
    />

    @if ($errorMessage)
        <p id="{{ $errorId }}" class="form-error" aria-live="polite">{{ $errorMessage }}</p>
    @endif
</div>

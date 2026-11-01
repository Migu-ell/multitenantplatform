@props([
    'label' => null,
    'type' => 'text',
    'name' => '',
    'value' => '',
    'placeholder' => '',
    'required' => false,
    'error' => null,
])

@php
    $fieldId = $attributes->get('id', $name);
    $message = $error ?? $errors->first($name);
    $errorId = $fieldId.'-error';
    $describedBy = trim(($attributes->get('aria-describedby') ?? '').($message ? ' '.$errorId : ''));
@endphp
<div class="field-group mb-4">
    @if ($label)
        <label for="{{ $fieldId }}" class="form-label">
            {{ $label }}
            @if ($required)
                <span aria-hidden="true" class="font-normal text-slate-600">(required)</span>
            @endif
        </label>
    @endif

    <input
        type="{{ $type }}"
        id="{{ $fieldId }}"
        name="{{ $name }}"
        value="{{ $type === 'password' ? '' : old($name, $value) }}"
        placeholder="{{ $placeholder }}"
        @if($required) required @endif
        @if ($message) aria-invalid="true" @endif
        @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
        {{ $attributes->except(['id', 'aria-describedby', ...($message ? ['aria-invalid'] : [])])->class(['form-control w-full']) }}
    />

    @if ($message)
        <p id="{{ $errorId }}" class="form-error">{{ $message }}</p>
    @endif
</div>

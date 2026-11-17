@props([
    'label' => null,
    'name' => '',
    'value' => '',
    'options' => [],
    'placeholder' => 'Select an option',
    'showPlaceholder' => true,
    'required' => false,
])

@php
    $fieldId = $attributes->get('id', $name);
    $message = $errors->first($name);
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

    <select
        id="{{ $fieldId }}"
        name="{{ $name }}"
        @if($required) required @endif
        @if ($message) aria-invalid="true" @endif
        @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
        {{ $attributes->except(['id', 'aria-describedby', ...($message ? ['aria-invalid'] : [])])->class(['form-control w-full']) }}
    >
        @if ($showPlaceholder)
            <option value="">{{ $placeholder }}</option>
        @endif
        @foreach($options as $key => $label)
            <option value="{{ $key }}" @if(old($name, $value) == $key) selected @endif>
                {{ $label }}
            </option>
        @endforeach
    </select>

    @if ($errors->has($name))
        <p id="{{ $errorId }}" class="form-error">{{ $message }}</p>
    @endif
</div>

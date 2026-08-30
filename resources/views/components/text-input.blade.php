@props(['disabled' => false])

@php
$name = (string) $attributes->get('name', '');
$type = (string) $attributes->get('type', 'text');
$safeName = preg_replace('/[^A-Za-z0-9\-_:.]/', '-', $name);
$fieldId = (string) $attributes->get('id', $safeName ?: 'field-'.\Illuminate\Support\Str::uuid());
$hasError = false;

if ($name !== '') {
    foreach ($errors->getBags() as $errorBag) {
        if ($errorBag->has($name)) {
            $hasError = true;
            break;
        }
    }
}

$errorId = $hasError ? "{$safeName}-error" : null;
$describedBy = implode(' ', array_filter([
    $attributes->get('aria-describedby'),
    $errorId,
]));
$placeholder = (string) $attributes->get('placeholder', '');
$resolvedPlaceholder = $type === 'tel' && ($placeholder === '' || str_contains($placeholder, '+63'))
    ? '09XXXXXXXXX'
    : $placeholder;
$autocomplete = $attributes->get('autocomplete', match ($type) {
    'email' => 'email',
    'tel' => 'tel',
    default => null,
});
@endphp

<input
    id="{{ $fieldId }}"
    @disabled($disabled)
    @if ($hasError) aria-invalid="true" @endif
    @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
    @if ($autocomplete) autocomplete="{{ $autocomplete }}" @endif
    @if ($type === 'tel') inputmode="numeric" pattern="09[0-9]{9}" minlength="11" maxlength="11" @endif
    {{ $attributes
        ->except(['id', 'aria-describedby', 'aria-invalid', 'autocomplete', 'inputmode', 'pattern', 'minlength', 'maxlength', 'placeholder'])
        ->merge(['placeholder' => $resolvedPlaceholder])
        ->class(['form-control placeholder:text-ink-muted']) }}
>

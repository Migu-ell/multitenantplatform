@props(['messages'])

@if ($messages)
    <ul data-input-error {{ $attributes->merge(['class' => 'text-sm text-red-700 space-y-1']) }}>
        @foreach ((array) $messages as $message)
            <li>{{ $message }}</li>
        @endforeach
    </ul>
@endif

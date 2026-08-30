@props([
    'bag' => 'default',
    'title' => 'Please fix the following errors:',
    'linkFields' => true,
])

@php
$errorBag = $errors->getBag($bag);
$summaryId = 'form-errors-'.\Illuminate\Support\Str::uuid();
@endphp

@if ($errorBag->any())
    <div
        id="{{ $summaryId }}"
        role="alert"
        aria-labelledby="{{ $summaryId }}-title"
        tabindex="-1"
        x-data
        x-init="$nextTick(() => $el.focus())"
        {{ $attributes->class(['alert alert-danger mb-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus']) }}
    >
        <h2 id="{{ $summaryId }}-title" class="text-app-label"> {{ $title }} </h2>
        <ul class="mt-2 list-disc space-y-1 pl-5">
            @foreach ($errorBag->messages() as $field => $messages)
                @php
                $fieldId = preg_replace('/[^A-Za-z0-9\-_:.]/', '-', (string) $field);
                @endphp
                @foreach ($messages as $message)
                    <li>
                        @if ($linkFields)
                            <a href="#{{ $fieldId }}" class="rounded-sm underline decoration-danger/40 underline-offset-2 hover:decoration-current">
                                {{ $message }}
                            </a>
                        @else
                            {{ $message }}
                        @endif
                    </li>
                @endforeach
            @endforeach
        </ul>
    </div>
@endif

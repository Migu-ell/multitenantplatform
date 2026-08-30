@props(['current'])

@php
$steps = [
    1 => 'Upload',
    2 => 'Map columns',
    3 => 'Review',
    4 => 'Result',
];
@endphp

<nav aria-label="Import progress" class="import-stepper">
    <ol>
        @foreach ($steps as $number => $label)
            @php
                $state = $number < $current ? 'complete' : ($number === $current ? 'current' : 'upcoming');
            @endphp
            <li @if ($state === 'current') aria-current="step" @endif data-state="{{ $state }}">
                <span class="import-step-number" aria-hidden="true">
                    @if ($state === 'complete')
                        <x-lucide name="check" class="h-4 w-4" />
                    @else
                        {{ $number }}
                    @endif
                </span>
                <span class="import-step-label">{{ $label }}</span>
            </li>
        @endforeach
    </ol>
</nav>

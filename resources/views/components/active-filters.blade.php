@props(['clearUrl', 'fields' => ['q' => 'Search', 'search' => 'Search', 'name' => 'Customer', 'status' => 'Status', 'sort' => 'Sort', 'date_from' => 'From', 'date_to' => 'To']])
@php
    $values = collect(request()->only(array_keys($fields)))
        ->filter(fn ($value, $key) => is_scalar($value) && filled($value) && $value !== 'all'
            && ! ($key === 'sort' && $value === 'newest')
            && ! ($key === 'direction' && in_array(request('sort', 'newest'), ['newest', 'oldest', 'name_asc', 'name_desc'])));
    $labels = ['name_asc' => 'Name A-Z', 'name_desc' => 'Name Z-A', 'oldest' => 'Oldest first', 'price' => 'Price', 'stock' => 'Stock', 'low' => 'Low stock', 'asc' => 'Ascending', 'desc' => 'Descending'];
@endphp
@if ($values->isNotEmpty())
    <div class="applied-filters" role="region" aria-label="Applied filters">
        <span class="inline-flex items-center gap-2 font-semibold"><x-lucide name="filter" class="h-4 w-4" aria-hidden="true" /> Applied filters</span>
        @foreach ($values as $key => $value)
            <span><span class="font-medium">{{ $fields[$key] }}:</span> {{ in_array($key, ['q', 'search', 'name', 'claim_q', 'date_from', 'date_to']) ? $value : ($labels[$value] ?? \Illuminate\Support\Str::headline($value)) }}</span>
        @endforeach
        <a href="{{ $clearUrl }}" class="inline-flex min-h-11 items-center font-semibold text-teal-700 underline-offset-4 hover:underline">Clear filters</a>
    </div>
@endif

@props(['paginator', 'id' => 'records-per-page'])

<div class="flex shrink-0 flex-col gap-3 border-t border-slate-200 bg-white px-4 py-3 sm:px-5 lg:flex-row lg:items-center lg:justify-between">
    <form method="GET" action="{{ url()->current() }}" class="flex items-center gap-2 text-sm text-slate-600">
        @foreach (request()->only(['q', 'search', 'name', 'sort', 'direction', 'status', 'stock_status', 'role', 'tenant_id', 'event_type', 'actor_role', 'outcome', 'date_from', 'date_to', 'month', 'movement']) as $key => $value)
            @if (is_scalar($value) && filled($value))
                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @endif
        @endforeach
        <label for="{{ $id }}" class="whitespace-nowrap">Rows per page</label>
        <select id="{{ $id }}" name="per_page" onchange="this.form.submit()" class="form-control pr-10">
            @foreach ([10, 15, 25, 50] as $size)
                <option value="{{ $size }}" @selected($paginator->perPage() === $size)>{{ $size }}</option>
            @endforeach
        </select>
    </form>

    <div class="min-w-0 overflow-x-auto">
        <x-analytics-pagination :paginator="$paginator" label="Result pages" />
    </div>
</div>

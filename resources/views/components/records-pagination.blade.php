@props(['paginator'])

<div class="flex shrink-0 flex-col gap-3 border-t border-slate-200 bg-white px-4 py-3 sm:px-5 lg:flex-row lg:items-center lg:justify-between">
    <form method="GET" action="{{ url()->current() }}" class="flex items-center gap-2 text-sm text-slate-600">
        @if (request()->filled('q'))
            <input type="hidden" name="q" value="{{ request('q') }}">
        @endif
        @if (request()->filled('sort'))
            <input type="hidden" name="sort" value="{{ request('sort') }}">
            <input type="hidden" name="direction" value="{{ request('direction', 'asc') }}">
        @endif
        <label for="records-per-page" class="whitespace-nowrap">Rows per page</label>
        <select id="records-per-page" name="per_page" onchange="this.form.submit()"
                class="rounded-lg border-slate-300 py-1.5 pl-2 pr-8 text-sm text-slate-900 focus:border-teal-600 focus:ring-teal-600">
            @foreach ([10, 15, 25, 50] as $size)
                <option value="{{ $size }}" @selected($paginator->perPage() === $size)>{{ $size }}</option>
            @endforeach
        </select>
    </form>

    <div class="min-w-0 overflow-x-auto">
        @if ($paginator->hasPages())
            {{ $paginator->onEachSide(1)->links() }}
        @else
            <p class="text-sm text-slate-600">Showing {{ $paginator->firstItem() ?? 0 }}-{{ $paginator->lastItem() ?? 0 }} of {{ $paginator->total() }}</p>
        @endif
    </div>
</div>

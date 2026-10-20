@props(['paginator', 'label', 'showControls' => false])

<div class="flex flex-wrap items-center justify-between gap-3 text-sm text-slate-600">
<p>Showing {{ $paginator->firstItem() ?? 0 }}–{{ $paginator->lastItem() ?? 0 }} of {{ number_format($paginator->total()) }}</p>
    @if ($showControls || $paginator->hasPages())
        <nav aria-label="{{ $label }}" class="flex items-center gap-2">
            @if ($paginator->onFirstPage())
                <button type="button" class="btn-secondary px-3" disabled>Previous</button>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="btn-secondary px-3">Previous</a>
            @endif
            <span class="whitespace-nowrap tabular-nums">{{ $paginator->currentPage() }} / {{ $paginator->lastPage() }}</span>
            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="btn-secondary px-3">Next</a>
            @else
                <button type="button" class="btn-secondary px-3" disabled>Next</button>
            @endif
        </nav>
    @endif
</div>

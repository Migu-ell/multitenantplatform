@props(['paginator', 'label', 'showControls' => false])

<div class="flex flex-wrap items-center justify-between gap-3 text-sm text-slate-600">
<p>Showing {{ $paginator->firstItem() ?? 0 }}–{{ $paginator->lastItem() ?? 0 }} of {{ number_format($paginator->total()) }}</p>
    @if ($showControls || $paginator->hasPages())
        <nav aria-label="{{ $label }}" class="flex items-center gap-2">
            @if ($paginator->onFirstPage())
                <button type="button" class="btn-secondary px-3" disabled><x-lucide name="chevron-left" class="h-4 w-4" aria-hidden="true" /> Previous</button>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="btn-secondary px-3"><x-lucide name="chevron-left" class="h-4 w-4" aria-hidden="true" /> Previous</a>
            @endif
            <span class="whitespace-nowrap tabular-nums" aria-label="Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}">{{ $paginator->currentPage() }} / {{ $paginator->lastPage() }}</span>
            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="btn-secondary px-3">Next <x-lucide name="chevron-right" class="h-4 w-4" aria-hidden="true" /></a>
            @else
                <button type="button" class="btn-secondary px-3" disabled>Next <x-lucide name="chevron-right" class="h-4 w-4" aria-hidden="true" /></button>
            @endif
        </nav>
    @endif
</div>

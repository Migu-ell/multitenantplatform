<x-layouts.app title="Past import records">
    <div class="page-shell import-workspace">
        <header class="import-page-header">
            <div>
                <a href="{{ route('app.products.index') }}" class="btn-ghost -ml-3 mb-3">
                    <x-lucide name="arrow-right" class="h-4 w-4 rotate-180" /> Back to inventory
                </a>
                <h1 class="page-heading">Past import records</h1>
                <p class="page-subheading">View saved results. New history imports are handled separately by an administrator.</p>
            </div>
        </header>

        <section class="surface-panel" aria-labelledby="history-records-heading">
            <h2 id="history-records-heading" class="section-heading">Recent records</h2>
            @if ($recentBatches->isEmpty())
                <p class="mt-3 text-ink-muted">No past import records are saved for this shop.</p>
            @else
                <div class="import-history-list">
                    @foreach ($recentBatches as $recentBatch)
                        <a href="{{ route('app.history-imports.show', $recentBatch) }}" class="import-history-row focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-600">
                            <span><span class="block font-semibold text-ink">{{ str($recentBatch->kind)->headline() }} · {{ $recentBatch->created_at->format('M j, Y g:i A') }}</span><span class="mt-1 block text-app-body-sm text-ink-muted">{{ $recentBatch->source_system ?: 'Unlabeled source' }}</span></span>
                            <span class="status-badge status-{{ (int) ($recentBatch->preview['error_count'] ?? 0) > 0 ? 'failed' : $recentBatch->status }}">{{ $recentBatch->status === 'ready' && (int) ($recentBatch->preview['error_count'] ?? 0) > 0 ? 'Needs review' : str($recentBatch->status)->headline() }}</span>
                        </a>
                    @endforeach
                </div>
            @endif
        </section>
    </div>
</x-layouts.app>

@php
    $preview = $preview ?? [];
    $rowErrors = $errors ?? ($preview['errors'] ?? []);
    $status = $batch->status;
    $errorCount = (int) ($preview['error_count'] ?? count($rowErrors));
    $statusLabel = $status === 'ready' && $errorCount > 0 ? 'Needs correction' : str($status)->headline();
    $isReady = $status === 'ready' && $errorCount === 0;
    $isWorking = in_array($status, ['queued', 'importing'], true);
    $kindLabel = $batch->kind === 'repairs' ? 'repair' : 'sales';
@endphp
<x-layouts.app title="History import {{ str($status)->headline() }}">
    <div class="page-shell import-workspace">
        <header class="import-page-header">
            <div>
                <a href="{{ route('app.history-imports.index') }}" class="btn-ghost -ml-3 mb-3"><x-lucide name="arrow-right" class="h-4 w-4 rotate-180" /> Import history</a>
                <h1 class="page-heading">{{ str($kindLabel)->headline() }} history import</h1>
                <p class="page-subheading">Check the original dates, record counts, and issues before importing.</p>
            </div>
            <span class="status-badge status-{{ $errorCount > 0 ? 'failed' : $status }}" aria-label="Import status: {{ $statusLabel }}">{{ $statusLabel }}</span>
        </header>

        @if (session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
        @if (session('error'))<div class="alert alert-danger" role="alert">{{ session('error') }}</div>@endif
        <x-form-errors />

        <section class="surface-panel import-primary-panel" aria-labelledby="history-preview-heading">
            <div class="import-panel-intro">
                <div class="import-icon-tile" aria-hidden="true"><x-lucide name="clipboard-check" class="h-6 w-6" /></div>
                <div><h2 id="history-preview-heading" class="section-heading">{{ $status === 'completed' ? 'Import result' : ($isWorking ? 'Import in progress' : 'History preview') }}</h2><p class="section-description">{{ $batch->source_system ?: 'Unlabeled source' }} · {{ $batch->timezone }} · import {{ str($batch->id)->substr(0, 8) }}</p></div>
            </div>

            @if ($isWorking)
                <div class="import-processing" role="status"><x-lucide name="refresh-cw" class="h-5 w-5" /><div><p class="font-semibold">Importing past records</p><p class="text-app-body-sm">You can leave this page and check the result later.</p></div><a href="{{ route('app.history-imports.show', $batch) }}" class="btn-secondary h-11 w-11 shrink-0 p-0 sm:ml-auto" aria-label="Refresh import status" title="Refresh import status"><x-lucide name="refresh-cw" class="h-4 w-4" aria-hidden="true" /></a></div>
            @endif

            <dl class="import-summary-rail">
                <div><dt>Source rows</dt><dd>{{ number_format($preview['source_rows'] ?? $batch->source_rows ?? 0) }}</dd></div>
                <div><dt>Records</dt><dd>{{ number_format($preview['record_count'] ?? $batch->record_count ?? 0) }}</dd></div>
                <div><dt>Already imported</dt><dd>{{ number_format($preview['existing_records'] ?? $batch->skipped_count ?? 0) }}</dd></div>
                <div><dt>Issues</dt><dd>{{ number_format($errorCount) }}</dd></div>
            </dl>

            @if ($batch->kind === 'sales' && !empty($preview))
                <p class="mt-5 text-sm text-slate-700"><strong>Sale lines:</strong> {{ number_format($preview['line_count'] ?? 0) }}. <strong>Matched products:</strong> {{ number_format($preview['matched_products'] ?? 0) }}. <strong>Unmatched products:</strong> {{ number_format($preview['unmatched_products'] ?? 0) }}.</p>
            @endif

            @if ($dateMin || $dateMax)
                <p class="mt-5 text-sm text-slate-700"><strong>Original date range ({{ $batch->timezone }}):</strong> {{ $dateMin ?? 'Unknown' }} to {{ $dateMax ?? 'Unknown' }}</p>
            @endif
            @if ($batch->kind === 'sales' && $batch->include_inventory)
                <p class="mt-3 text-sm text-slate-700"><strong>Missing products to add:</strong> {{ number_format($preview['new_products'] ?? 0) }}. Existing product stock is preserved.</p>
            @endif
            @if ($status === 'completed')
                <dl class="import-result-breakdown"><div><dt>Imported records</dt><dd>{{ number_format($batch->created_count ?? 0) }}</dd></div><div><dt>Already imported</dt><dd>{{ number_format($batch->skipped_count ?? 0) }}</dd></div></dl>
            @endif

            @if ($errorCount > 0)
                <section class="import-error-report" aria-labelledby="history-errors-heading">
                    <h3 id="history-errors-heading" class="text-app-title">Rows to correct</h3>
                    <p class="mt-1 text-app-body-sm text-ink-muted">Correct the source file and upload it again. File contents are hidden here.@if ($errorCount > count($rowErrors)) The first {{ count($rowErrors) }} of {{ number_format($errorCount) }} issues are listed below.@endif</p>
                    @if ($rowErrors !== [])
                        <div class="mt-4 overflow-x-auto"><table class="min-w-full text-left text-app-body-sm"><thead><tr><th scope="col">Source row</th><th scope="col">Field</th><th scope="col">Issue</th></tr></thead><tbody>@foreach ($rowErrors as $rowError)<tr><td>{{ ($rowError['row'] ?? 0) > 0 ? $rowError['row'] : 'File' }}</td><td>{{ str($rowError['field'] ?? 'record')->replace('_', ' ')->headline() }}</td><td>{{ match ($rowError['code'] ?? '') { 'product_missing' => 'Match this SKU to an existing product, or add a new product before importing.', 'technician_missing' => 'Use the email of an active technician in this shop.', 'customer_missing' => 'Use an existing customer email, or leave the optional customer email blank.', 'duplicate_source_id' => 'Use one unique source ID per record.', default => str($rowError['code'] ?? 'Invalid record')->replace('_', ' ')->headline() } }}</td></tr>@endforeach</tbody></table></div>
                    @endif
                </section>
            @endif

            @if ($isReady)
                <div class="alert alert-warning mt-6" role="note">These are past {{ $kindLabel }} records. Importing them does not record new cash or reduce current stock. Records already imported are skipped; a changed record with the same source ID stops the import.</div>
                <form method="POST" action="{{ route('app.history-imports.confirm', $batch) }}" class="import-form-section">
                    @csrf
                    <input type="hidden" name="batch_version" value="{{ $batch->version }}">
                    <input type="hidden" name="confirmation_token" value="{{ $confirmationToken }}">
                    <label class="import-confirmation"><input type="checkbox" name="confirm_import" value="1" required><span>I reviewed the counts and original dates. I understand that I cannot undo this import with one click.</span></label>
                    <div class="import-actions"><a href="{{ route('app.history-imports.index') }}" class="btn-secondary">Cancel</a><button type="submit" class="btn-primary">Import history</button></div>
                </form>
            @elseif ($status === 'uploaded')
                <div class="import-actions"><a href="{{ route('app.history-imports.mapping', $batch) }}" class="btn-primary">Review mapping</a></div>
            @elseif ($status === 'ready' && $errorCount > 0)
                <div class="import-actions"><a href="{{ route('app.history-imports.index') }}" class="btn-primary">Upload a corrected file</a></div>
            @elseif (in_array($status, ['failed', 'completed'], true))
                <div class="import-actions"><a href="{{ route('app.history-imports.index') }}" class="btn-primary">Start another import</a></div>
            @endif
        </section>
    </div>
</x-layouts.app>

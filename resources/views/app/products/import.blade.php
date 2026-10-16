<x-layouts.app title="Import products">
    <div class="page-shell import-workspace">
        <header class="import-page-header">
            <div>
                <a href="{{ route('app.products.index') }}" class="btn-ghost -ml-3 mb-3">
                    <x-lucide name="arrow-right" class="h-4 w-4 rotate-180" />
                    Back to inventory
                </a>
                <h1 class="page-heading">Import products</h1>
                <p class="page-subheading">Fill in the sample format, then upload it to review your products and starting quantities.</p>
            </div>
            <a href="{{ route('app.products.import.template') }}" class="btn-secondary shrink-0 whitespace-nowrap">
                <x-lucide name="download" class="h-4 w-4" />
                Download product template
            </a>
        </header>

        <x-import-stepper :current="1" />

        <details class="surface-panel p-4 sm:p-6">
            <summary class="cursor-pointer font-semibold text-ink">Product template columns</summary>
            <p class="mt-3 text-sm text-ink-muted">Use one product per row. Keep the downloaded headings and remove the sample row. Optional columns can stay blank.</p>
            <div class="mt-4 overflow-x-auto" tabindex="0" role="region" aria-label="Inventory format columns">
                <table class="table-soft w-full min-w-[420px]">
                    <thead><tr><th scope="col">Column</th><th scope="col">Required</th><th scope="col">What to enter</th></tr></thead>
                    <tbody>
                        @foreach ($formatFields as $field => $description)
                            <tr><td>{{ $field }}</td><td>{{ $description['required'] ? 'Yes' : 'Optional' }}</td><td>{{ $description['help'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>

        @if (session('error'))
            <div class="alert alert-danger" role="alert">
                <p class="font-semibold">Upload stopped</p>
                <p class="mt-1">{{ session('error') }}</p>
            </div>
        @endif

        <section class="surface-panel import-primary-panel" aria-labelledby="upload-heading">
            <div class="import-panel-intro">
                <div class="import-icon-tile" aria-hidden="true">
                    <x-lucide name="file-up" class="h-6 w-6" />
                </div>
                <div>
                    <h2 id="upload-heading" class="section-heading">Upload your completed format</h2>
                    <p class="section-description">SKU, product name, and selling price are required for each row. Keep the column headings in the downloaded file.</p>
                </div>
            </div>

            <x-form-errors />

            <form
                method="POST"
                action="{{ route('app.products.import') }}"
                enctype="multipart/form-data"
                class="import-form-section"
            >
                @csrf
                <input type="hidden" name="upload_token" value="{{ $uploadToken }}">

                <div class="field-group">
                    <label for="inventory_file" class="form-label">
                        Product file <span class="font-normal text-ink-muted">(required)</span>
                    </label>
                    <p id="inventory-file-help" class="form-help">
                        Upload the completed template as CSV or XLSX. Maximum size: {{ $maximumMegabytes }} MB.
                        Keep the exact column headings. For XLSX, put your products on the first worksheet.
                    </p>
                    <input
                        id="inventory_file"
                        type="file"
                        name="inventory_file"
                        accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        required
                        @error('inventory_file') aria-invalid="true" @enderror
                        aria-describedby="inventory-file-help @error('inventory_file') inventory-file-error @enderror"
                        class="form-control import-file-control"
                    >
                    @error('inventory_file')
                        <p id="inventory-file-error" class="form-error" aria-live="polite">{{ $message }}</p>
                    @enderror
                </div>

                <div class="import-format-notes" aria-label="Import guidance">
                    <p><strong>Before upload:</strong> remove the sample row and add one product per row. Optional columns can be left blank.</p>
                    <p><strong>Before changes:</strong> you will see validation results and confirm how existing SKUs are handled. Opening stock applies only to new products.</p>
                </div>

                <div class="import-actions">
                    <a href="{{ route('app.products.index') }}" class="btn-secondary">Cancel</a>
                    <button type="submit" class="btn-primary">
                        Upload and review
                        <x-lucide name="arrow-right" class="h-4 w-4" />
                    </button>
                </div>
            </form>
        </section>

        @if ($recentBatches->isNotEmpty())
            <section class="import-history" aria-labelledby="recent-imports-heading">
                <div>
                    <h2 id="recent-imports-heading" class="section-heading">Recent imports</h2>
                    <p class="section-description">Open a previous import to see its result.</p>
                </div>
                <div class="import-history-list">
                    @foreach ($recentBatches as $recentBatch)
                        <a href="{{ route('app.products.import.show', $recentBatch) }}" class="import-history-row">
                            <span>
                                <span class="font-semibold text-ink">Import {{ $recentBatch->created_at->format('M j, Y g:i A') }}</span>
                                <span class="mt-1 block text-app-body-sm text-ink-muted">
                                    {{ number_format($recentBatch->total_rows) }} rows
                                </span>
                            </span>
                            <span class="status-badge status-{{ $recentBatch->status->value }}">
                                {{ str($recentBatch->status->value)->headline() }}
                            </span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
</x-layouts.app>

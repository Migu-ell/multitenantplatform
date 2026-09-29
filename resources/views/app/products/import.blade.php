<x-layouts.app title="Import inventory">
    <div class="page-shell import-workspace">
        <header class="import-page-header">
            <div>
                <a href="{{ route('app.products.index') }}" class="btn-ghost -ml-3 mb-3">
                    <x-lucide name="arrow-right" class="h-4 w-4 rotate-180" />
                    Back to inventory
                </a>
                <h1 class="page-heading">Import inventory</h1>
                <p class="page-subheading">
                    Bring products and opening stock into this shop using a spreadsheet or a verified CESSNET export.
                </p>
            </div>
            <a href="{{ route('app.products.import.template') }}" class="btn-secondary">
                <x-lucide name="download" class="h-4 w-4" />
                Download CSV template
            </a>
        </header>

        <x-import-stepper :current="1" />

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
                    <h2 id="upload-heading" class="section-heading">Choose the source file</h2>
                    <p class="section-description">
                        CESSNET validates and previews the file before it writes any inventory records.
                    </p>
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
                        Inventory file <span class="font-normal text-ink-muted">(required)</span>
                    </label>
                    <p id="inventory-file-help" class="form-help">
                        CSV and XLSX files can use your own column headings. SQL and TXT files must match the supported
                        CESSNET legacy export. Maximum size: {{ $maximumMegabytes }} MB.
                    </p>
                    <input
                        id="inventory_file"
                        type="file"
                        name="inventory_file"
                        accept=".csv,.xlsx,.sql,.txt,text/csv,text/plain,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        required
                        @error('inventory_file') aria-invalid="true" @enderror
                        aria-describedby="inventory-file-help @error('inventory_file') inventory-file-error @enderror"
                        class="form-control import-file-control"
                    >
                    @error('inventory_file')
                        <p id="inventory-file-error" class="form-error" aria-live="polite">{{ $message }}</p>
                    @enderror
                </div>

                <div class="import-format-notes" aria-label="Supported import paths">
                    <p><strong>Spreadsheet:</strong> choose the worksheet, then map your columns to inventory fields.</p>
                    <p><strong>CESSNET export:</strong> categories, products, and opening stock use a fixed verified mapping.</p>
                    <p>Only category and product records are copied. Users, customers, sales, repairs, quotations, packages, returns, activity logs, and other legacy tables are ignored.</p>
                </div>

                <div class="import-actions">
                    <a href="{{ route('app.products.index') }}" class="btn-secondary">Cancel</a>
                    <button type="submit" class="btn-primary">
                        Upload and continue
                        <x-lucide name="arrow-right" class="h-4 w-4" />
                    </button>
                </div>
            </form>
        </section>

        @if ($recentBatches->isNotEmpty())
            <section class="import-history" aria-labelledby="recent-imports-heading">
                <div>
                    <h2 id="recent-imports-heading" class="section-heading">Recent imports</h2>
                    <p class="section-description">Open a previous attempt to review its safe result summary.</p>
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

@php
    $isReady = $import['status'] === 'ready';
    $isRunning = in_array($import['status'], ['validating', 'importing'], true) || $import['queued'];
    $step = $import['terminal'] ? 3 : 2;
@endphp

<x-layouts.app title="Product import {{ $import['status_label'] }}">
    <div
        class="page-shell import-workspace"
        x-data="inventoryImportStatus"
        data-status-url="{{ route('app.products.import.status', $batch) }}"
        data-poll="{{ $isRunning ? 'true' : 'false' }}"
        data-updated-at="{{ $import['updated_at'] }}"
    >
        <header class="import-page-header">
            <div>
                <a href="{{ route('app.products.import.form') }}" class="btn-ghost -ml-3 mb-3">
                    <x-lucide name="arrow-right" class="h-4 w-4 rotate-180" />
                    Back to product imports
                </a>
                <h1 class="page-heading">Product import</h1>
                <p class="page-subheading">Check the counts and see what happened to this import.</p>
            </div>
            <span class="status-badge status-{{ $import['status'] }}" x-text="statusLabel">
                {{ $import['status_label'] }}
            </span>
        </header>

        <x-import-stepper :current="$step" />

        @if (session('success'))
            <div class="alert alert-success" role="status">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger" role="alert">{{ session('error') }}</div>
        @endif

        <section class="surface-panel import-primary-panel" aria-labelledby="result-heading">
            <div class="import-panel-intro">
                <div class="import-icon-tile" aria-hidden="true">
                    <x-lucide name="{{ $import['terminal'] && $import['status'] === 'completed' ? 'circle-check' : 'clipboard-check' }}" class="h-6 w-6" />
                </div>
                <div>
                    <h2 id="result-heading" class="section-heading">
                        @if ($isReady && ! $import['queued'])
                            Ready for confirmation
                        @elseif ($isRunning)
                            Import in progress
                        @else
                            {{ $import['status_label'] }} result
                        @endif
                    </h2>
                    <p class="section-description">{{ $import['adapter_label'] }} · import {{ str($import['id'])->substr(0, 8) }}</p>
                </div>
            </div>

            @if ($isRunning)
                <div class="import-processing" role="status">
                    <x-lucide name="refresh-cw" class="h-5 w-5 animate-spin motion-reduce:animate-none" />
                    <div>
                        <p class="font-semibold text-ink">{{ $import['queued'] ? 'Waiting to import' : 'Adding and updating products' }}</p>
                        <p class="text-app-body-sm text-ink-muted">You can leave this page and check the result later. Please do not submit the import again.</p>
                    </div>
                    <button type="button" class="btn-secondary ml-auto h-11 w-11 shrink-0 p-0" x-on:click="refresh" x-bind:disabled="loading" x-bind:aria-busy="loading.toString()" aria-label="Refresh import status" title="Refresh import status">
                        <x-lucide name="refresh-cw" class="h-4 w-4" aria-hidden="true" />
                    </button>
                </div>
                <p
                    class="mt-3 text-app-body-sm"
                    x-bind:class="offline || delayed ? 'text-danger' : 'text-ink-muted'"
                    x-text="freshnessLabel()"
                    aria-live="polite"
                >
                    Checking for updates…
                </p>
            @endif

            <dl class="import-summary-rail">
                <div><dt>Source rows</dt><dd>{{ number_format($import['total_rows']) }}</dd></div>
                <div><dt>Valid rows</dt><dd>{{ number_format($import['valid_rows']) }}</dd></div>
                @if ($isReady || $import['status'] === 'completed')
                    <div><dt>Existing SKUs</dt><dd>{{ number_format($import['existing_sku_count']) }}</dd></div>
                    <div><dt>New products</dt><dd>{{ number_format($import['new_row_count']) }}</dd></div>
                @endif
            </dl>

            @if ($import['failure_message'])
                <div class="alert alert-danger mt-6" role="alert">
                    <p class="font-semibold">Import stopped</p>
                    <p class="mt-1">{{ $import['failure_message'] }}</p>
                </div>
            @endif

            @if ($import['status'] === 'uploaded')
                <div class="import-actions">
                    <a href="{{ route('app.products.import.form') }}" class="btn-primary">Upload the product template again</a>
                </div>
            @endif

            @if ($import['errors'] !== [])
                <section class="import-error-report" aria-labelledby="row-errors-heading">
                    <h3 id="row-errors-heading" class="text-app-title">Rows to correct</h3>
                    <p class="mt-1 text-app-body-sm text-ink-muted">Correct these rows in your file and upload it again. File contents are hidden here.</p>
                    <div class="mt-4 overflow-x-auto">
                        <table class="min-w-full text-left text-app-body-sm">
                            <thead><tr><th>Source row</th><th>Field</th><th>Issue</th></tr></thead>
                            <tbody>
                                @foreach ($import['errors'] as $error)
                                    <tr><td>{{ $error['row'] }}</td><td>{{ $error['field'] }}</td><td>{{ $error['message'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif

            @if ($isReady && ! $import['queued'])
                <form method="POST" action="{{ route('app.products.import.confirm', $batch) }}" class="import-form-section">
                    @csrf
                    <input type="hidden" name="batch_version" value="{{ $batch->version }}">
                    <input type="hidden" name="confirmation_token" value="{{ $confirmationToken }}">

                    <fieldset>
                        <legend class="form-label">When an SKU already exists</legend>
                        <p class="form-help">The default stops the import if a SKU already exists. Updating an existing product never changes its stock.</p>
                        <div class="import-strategy-list">
                            @foreach ([
                                'fail' => ['Stop the import', 'Write nothing when any existing SKU is found.'],
                                'skip' => ['Skip existing SKUs', 'Create only products whose SKUs are new.'],
                                'update' => ['Update product details', 'Update names, prices, categories, and units without changing stock.'],
                            ] as $value => [$label, $help])
                                <label class="import-strategy-option">
                                    <input type="radio" name="duplicate_strategy" value="{{ $value }}" @checked(old('duplicate_strategy', 'fail') === $value)>
                                    <span><strong>{{ $label }}</strong><small>{{ $help }}</small></span>
                                </label>
                            @endforeach
                        </div>
                        @error('duplicate_strategy')<p class="form-error" role="alert">{{ $message }}</p>@enderror
                    </fieldset>

                    <label class="import-confirmation">
                        <input type="checkbox" name="confirm_import" value="1" required @checked(old('confirm_import'))>
                        <span>I reviewed the counts and understand that I cannot undo this import with one click.</span>
                    </label>
                    @error('confirm_import')<p class="form-error" role="alert">{{ $message }}</p>@enderror

                    <div class="import-actions">
                        <a href="{{ route('app.products.import.form') }}" class="btn-secondary">Cancel</a>
                        <button type="submit" class="btn-primary">Confirm product import</button>
                    </div>
                </form>
            @elseif ($import['terminal'])
                <dl class="import-result-breakdown">
                    <div><dt>Created products</dt><dd>{{ number_format($import['created_rows']) }}</dd></div>
                    <div><dt>Updated products</dt><dd>{{ number_format($import['updated_rows']) }}</dd></div>
                    <div><dt>Skipped products</dt><dd>{{ number_format($import['skipped_rows']) }}</dd></div>
                    <div><dt>Invalid rows</dt><dd>{{ number_format($import['invalid_rows']) }}</dd></div>
                </dl>

                <div class="import-actions">
                    <a href="{{ route('app.products.import.report', $batch) }}" class="btn-secondary">
                        <x-lucide name="download" class="h-4 w-4" />
                        Download result report
                    </a>
                    <a href="{{ route('app.products.import.form') }}" class="btn-primary">Start another import</a>
                </div>
            @endif
        </section>
    </div>
</x-layouts.app>

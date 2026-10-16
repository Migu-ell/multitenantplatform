<x-layouts.app title="Import history">
    <div class="page-shell import-workspace">
        <header class="import-page-header">
            <div>
                <a href="{{ route('app.products.index') }}" class="btn-ghost -ml-3 mb-3">
                    <x-lucide name="arrow-right" class="h-4 w-4 rotate-180" /> Back to inventory
                </a>
                <h1 class="page-heading">Import history</h1>
                <p class="page-subheading">Add past sales or repairs for reports and forecasts.</p>
            </div>
        </header>

        @if (session('error'))
            <div class="alert alert-danger" role="alert">{{ session('error') }}</div>
        @endif
        @if (session('success'))
            <div class="alert alert-success" role="status">{{ session('success') }}</div>
        @endif

        <section class="surface-panel import-primary-panel" aria-labelledby="history-upload-heading" x-data="{ kind: @js(old('kind', 'sales')), sqlFile: false }">
            <div class="import-panel-intro">
                <div class="import-icon-tile" aria-hidden="true"><x-lucide name="file-up" class="h-6 w-6" /></div>
                <div>
                    <h2 id="history-upload-heading" class="section-heading">Choose your history file</h2>
                    <p class="section-description">Upload a file, match its columns, and review the records before importing.</p>
                </div>
            </div>

            <x-form-errors />

            <form method="POST" action="{{ route('app.history-imports.upload') }}" enctype="multipart/form-data" class="import-form-section">
                @csrf
                <input type="hidden" name="upload_token" value="{{ $uploadToken }}">

                <fieldset class="field-group">
                    <legend class="form-label">History type</legend>
                    <div class="mt-2 flex flex-wrap gap-x-7 gap-y-3">
                        <label class="flex min-h-11 items-center gap-2 text-sm text-slate-800"><input type="radio" name="kind" value="sales" x-model="kind" @checked(old('kind', 'sales') === 'sales')> Sales</label>
                        <label class="flex min-h-11 items-center gap-2 text-sm text-slate-800"><input type="radio" name="kind" value="repairs" x-model="kind" @checked(old('kind') === 'repairs')> Repairs</label>
                    </div>
                    @error('kind')<p class="form-error" role="alert">{{ $message }}</p>@enderror
                </fieldset>

                <div class="field-group">
                    <label for="history_file" class="form-label">History file <span class="font-normal text-ink-muted">(required)</span></label>
                    <p id="history-file-help" class="form-help">Sales: CSV, XLSX, or verified CESSNET SQL/TXT export. Other SQL files are not supported. Repairs: CSV or XLSX. Maximum size: {{ $maximumMegabytes }} MB.</p>
                    <p class="form-help">Each file can contain up to {{ number_format($maximumRows) }} rows and {{ number_format($maximumRecords) }} records. XLSX files can contain up to {{ number_format($maximumXlsxCells) }} cells. Split larger exports into smaller files.</p>
                    <input id="history_file" name="history_file" type="file" accept=".csv,.xlsx,.sql,.txt,text/csv,text/plain,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required class="form-control import-file-control" aria-describedby="history-file-help @error('history_file') history-file-error @enderror" @error('history_file') aria-invalid="true" @enderror x-on:change="sqlFile = /\.(sql|txt)$/i.test($event.target.files?.[0]?.name ?? '')">
                    @error('history_file')<p id="history-file-error" class="form-error" role="alert">{{ $message }}</p>@enderror
                </div>

                <div class="grid gap-5 sm:grid-cols-2">
                    <div class="field-group">
                        <label for="source_system" class="form-label">Source label <span class="font-normal text-ink-muted">(optional)</span></label>
                        <p id="source-system-help" class="form-help">Use the same label for each export from the same system. This helps identify records already imported.</p>
                        <input id="source_system" name="source_system" type="text" maxlength="64" value="{{ old('source_system') }}" class="form-control" aria-describedby="source-system-help @error('source_system') source-system-error @enderror" @error('source_system') aria-invalid="true" @enderror placeholder="e.g. old shop system">
                        @error('source_system')<p id="source-system-error" class="form-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <div class="field-group">
                        <label for="timezone" class="form-label">Time zone</label>
                        <p id="timezone-help" class="form-help">Used to interpret dates in the source file.</p>
                        <select id="timezone" name="timezone" class="form-control" aria-describedby="timezone-help @error('timezone') timezone-error @enderror" @error('timezone') aria-invalid="true" @enderror>
                            <option value="Asia/Manila" @selected(old('timezone', 'Asia/Manila') === 'Asia/Manila')>Philippines (Asia/Manila)</option>
                            <option value="UTC" @selected(old('timezone') === 'UTC')>UTC</option>
                        </select>
                        @error('timezone')<p id="timezone-error" class="form-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                </div>

                <label class="import-confirmation" x-show="kind === 'sales' && sqlFile" x-cloak>
                    <input type="checkbox" name="include_inventory" value="1" x-bind:disabled="kind !== 'sales' || !sqlFile" @checked(old('include_inventory') === '1')>
                    <span><strong class="block">Add missing products from this CESSNET export</strong>Existing products and stock stay unchanged. Missing products can be added from this verified export.</span>
                </label>

                <div class="import-format-notes" role="note">
                    <p><strong>Past sales:</strong> keep their original dates for reports and forecasts. Importing them does not record new cash or reduce current stock.</p>
                    <p><strong>Past repairs:</strong> use a separate CSV/XLSX file. Technician email must match an existing technician; customer email, when supplied, must match an existing customer.</p>
                    <p><strong>CESSNET SQL/TXT:</strong> reads only verified sales, sale items, and linked quotation labor. The file is never run as SQL. Users and passwords are not copied.</p>
                </div>

                <div class="flex flex-wrap gap-3 text-sm">
                    <a href="{{ route('app.history-imports.template', ['kind' => 'sales']) }}" class="font-semibold text-teal-700 underline underline-offset-2 hover:text-teal-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-600">Sales CSV template</a>
                    <a href="{{ route('app.history-imports.template', ['kind' => 'repairs']) }}" class="font-semibold text-teal-700 underline underline-offset-2 hover:text-teal-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-600">Repairs CSV template</a>
                </div>

                <div class="import-actions">
                    <a href="{{ route('app.products.index') }}" class="btn-secondary">Cancel</a>
                    <button type="submit" class="btn-primary">Upload and continue <x-lucide name="arrow-right" class="h-4 w-4" /></button>
                </div>
            </form>
        </section>

        @if ($recentBatches->isNotEmpty())
            <section class="import-history" aria-labelledby="history-recent-heading">
                <div><h2 id="history-recent-heading" class="section-heading">Recent history imports</h2><p class="section-description">Review a previous preview or result.</p></div>
                <div class="import-history-list">
                    @foreach ($recentBatches as $recentBatch)
                        <a href="{{ route('app.history-imports.show', $recentBatch) }}" class="import-history-row focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-600">
                            <span><span class="block font-semibold text-ink">{{ str($recentBatch->kind)->headline() }} · {{ $recentBatch->created_at->format('M j, Y g:i A') }}</span><span class="mt-1 block text-app-body-sm text-ink-muted">{{ $recentBatch->source_system ?: 'Unlabeled source' }}</span></span>
                            <span class="status-badge status-{{ (int) ($recentBatch->preview['error_count'] ?? 0) > 0 ? 'failed' : $recentBatch->status }}">{{ $recentBatch->status === 'ready' && (int) ($recentBatch->preview['error_count'] ?? 0) > 0 ? 'Needs correction' : str($recentBatch->status)->headline() }}</span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
</x-layouts.app>

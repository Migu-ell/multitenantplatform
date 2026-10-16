@php
    $fixedMapping = ($inspection['adapter'] ?? '') === 'cessnet_sql_v1';
    $headers = $inspection['headers'] ?? [];
    $worksheets = $inspection['worksheets'] ?? [];
    $selectedWorksheet = $inspection['worksheet'] ?? null;
    $requiredFields = $batch->kind === 'sales'
        ? ['source_id', 'sold_at', 'sku', 'quantity', 'unit_price', 'total', 'paid']
        : ['source_id', 'device', 'technician_email', 'status', 'created_at'];
@endphp
<x-layouts.app title="Map history columns">
    <div class="page-shell import-workspace">
        <header>
            <a href="{{ route('app.history-imports.index') }}" class="btn-ghost -ml-3 mb-3"><x-lucide name="arrow-right" class="h-4 w-4 rotate-180" /> Start another import</a>
            <h1 class="page-heading">Map {{ $batch->kind === 'repairs' ? 'repair' : 'sales' }} history</h1>
            <p class="page-subheading">Match your file's columns to the fields below. You can review the result before importing.</p>
        </header>

        <section class="surface-panel import-primary-panel" aria-labelledby="history-mapping-heading">
            <div class="import-panel-intro">
                <div class="import-icon-tile" aria-hidden="true"><x-lucide name="columns-3" class="h-6 w-6" /></div>
                <div>
                    <h2 id="history-mapping-heading" class="section-heading">{{ $fixedMapping ? 'CESSNET fields' : 'Match columns' }}</h2>
                    <p class="section-description">{{ $batch->source_system ?: 'Unlabeled source' }} · {{ strtoupper($batch->format) }} file</p>
                </div>
            </div>

            <x-form-errors />

            @if (($inspection['adapter'] ?? '') === 'xlsx' && count($worksheets) > 1)
                <form method="GET" action="{{ route('app.history-imports.mapping', $batch) }}" class="import-worksheet-picker">
                    <div class="field-group"><label for="history-worksheet" class="form-label">Worksheet</label><p id="history-worksheet-help" class="form-help">Choose the sheet whose first populated row has headings.</p><select id="history-worksheet" name="worksheet" class="form-control" aria-describedby="history-worksheet-help">@foreach ($worksheets as $worksheet)<option value="{{ $worksheet }}" @selected($selectedWorksheet === $worksheet)>{{ $worksheet }}</option>@endforeach</select></div>
                    <button type="submit" class="btn-secondary">Load worksheet</button>
                </form>
            @endif

            @if ($fixedMapping)
                <dl class="import-fixed-mapping" aria-label="CESSNET sales fields">
                    <div><dt>Sales</dt><dd>Past transaction identity, original date, and recorded totals</dd></div>
                    <div><dt>Sale items</dt><dd>Products, quantities, and recorded prices</dd></div>
                    @if ($batch->include_inventory)<div><dt>Catalog</dt><dd>Missing products may be added; existing products and stock are preserved.</dd></div>@endif
                </dl>
                <div class="alert alert-info mt-6" role="note">This verified format reads supported CESSNET tables only. It does not run SQL or copy users and passwords.</div>
            @else
                <p class="import-required-note">Choose a source heading for every required field. Leave optional fields at “Not included.” Each sales row represents one sale line; rows with the same source sale ID form one transaction.</p>
            @endif

            <form method="POST" action="{{ route('app.history-imports.prepare', $batch) }}" class="import-form-section">
                @csrf
                <input type="hidden" name="batch_version" value="{{ $batch->version }}">
                @if ($selectedWorksheet)<input type="hidden" name="worksheet" value="{{ $selectedWorksheet }}">@endif
                @unless ($fixedMapping)
                    <div class="import-mapping-list">
                        @foreach ($mappingFields as $field)
                            <div class="import-mapping-row">
                                <div><label for="history-mapping-{{ $field }}" class="form-label">{{ str($field)->replace('_', ' ')->headline() }}@if (in_array($field, $requiredFields, true)) <span class="text-sm font-normal text-ink-muted">(required)</span>@endif</label></div>
                                <div>
                                    <select id="history-mapping-{{ $field }}" name="mapping[{{ $field }}]" class="form-control" @if (in_array($field, $requiredFields, true)) required @endif @error("mapping.{$field}") aria-invalid="true" @enderror aria-describedby="@error("mapping.{$field}") history-mapping-{{ $field }}-error @enderror">
                                        <option value="">Not included</option>
                                        @foreach ($headers as $header)<option value="{{ $header }}" @selected(old("mapping.{$field}", $suggestedMapping[$field] ?? '') === $header)>{{ $header !== '' ? $header : 'Unnamed column' }}</option>@endforeach
                                    </select>
                                    @error("mapping.{$field}")<p id="history-mapping-{{ $field }}-error" class="form-error" role="alert">{{ $message }}</p>@enderror
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endunless
                <div class="alert alert-warning" role="note">You can review the full file before importing. History and stock stay unchanged until you confirm.</div>
                <div class="import-actions"><a href="{{ route('app.history-imports.index') }}" class="btn-secondary">Cancel</a><button type="submit" class="btn-primary">Validate and review <x-lucide name="arrow-right" class="h-4 w-4" /></button></div>
            </form>
        </section>
    </div>
</x-layouts.app>

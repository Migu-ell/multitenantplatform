<x-layouts.app title="Map inventory columns">
    <div class="page-shell import-workspace">
        <header>
            <a href="{{ route('app.products.import.form') }}" class="btn-ghost -ml-3 mb-3">
                <x-lucide name="arrow-right" class="h-4 w-4 rotate-180" />
                Start another import
            </a>
            <h1 class="page-heading">Map inventory columns</h1>
            <p class="page-subheading">
                Check that SKU, product name, and selling price match the columns in your file. No products are changed yet.
            </p>
        </header>

        <x-import-stepper :current="2" />

        <section class="surface-panel import-primary-panel" aria-labelledby="mapping-heading">
            <div class="import-panel-intro">
                <div class="import-icon-tile" aria-hidden="true">
                    <x-lucide name="columns-3" class="h-6 w-6" />
                </div>
                <div>
                    <h2 id="mapping-heading" class="section-heading">
                        {{ $inspection['read_only_mapping'] ? 'Verified CESSNET mapping' : 'Source column mapping' }}
                    </h2>
                    <p class="section-description">
                        {{ number_format($inspection['source_rows']) }} source rows detected in a {{ $inspection['adapter'] === 'xlsx' ? 'workbook' : ($inspection['adapter'] === 'csv' ? 'spreadsheet' : 'legacy export') }}.
                    </p>
                </div>
            </div>

            <x-form-errors />

            @if ($inspection['adapter'] === 'xlsx' && count($inspection['worksheets']) > 1)
                <form method="GET" action="{{ route('app.products.import.mapping', $batch) }}" class="import-worksheet-picker">
                    <div class="field-group">
                        <label for="worksheet-picker" class="form-label">Worksheet</label>
                        <p id="worksheet-picker-help" class="form-help">Choose the sheet whose first populated row contains column headings.</p>
                        <select id="worksheet-picker" name="worksheet" class="form-control" aria-describedby="worksheet-picker-help">
                            @foreach ($inspection['worksheets'] as $worksheet)
                                <option value="{{ $worksheet }}" @selected($inspection['selected_worksheet'] === $worksheet)>{{ $worksheet }}</option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit" class="btn-secondary">Load worksheet</button>
                </form>
            @endif

            @if ($inspection['read_only_mapping'])
                <dl class="import-fixed-mapping" aria-label="CESSNET fields imported into this shop">
                    <div><dt>Product identity</dt><dd>SKU and product name</dd></div>
                    <div><dt>Catalog values</dt><dd>Price, cost, category, and units</dd></div>
                    <div><dt>Stock values</dt><dd>Opening stock and low-stock threshold</dd></div>
                </dl>

                <div class="alert alert-info mt-6" role="note">
                    This verified CESSNET format uses fixed fields. Users, customers, sales, repairs, and other tables are skipped.
                </div>
            @else
                <p class="import-required-note"><strong>Required shop format:</strong> SKU, product name, and selling price. The downloaded format should match automatically; review every selection before continuing.</p>
            @endif

            <form method="POST" action="{{ route('app.products.import.prepare', $batch) }}" class="import-form-section">
                @csrf
                <input type="hidden" name="batch_version" value="{{ $batch->version }}">
                @if ($inspection['selected_worksheet'])
                    <input type="hidden" name="worksheet" value="{{ $inspection['selected_worksheet'] }}">
                @endif

                @unless ($inspection['read_only_mapping'])
                    <div class="import-mapping-list">
                        @foreach ($mappingFields as $field => $definition)
                            <div class="import-mapping-row">
                                <div>
                                    <label for="mapping-{{ $field }}" class="form-label">
                                        {{ $definition['label'] }}
                                        @if ($definition['required'])
                                            <span class="font-normal text-ink-muted">(required)</span>
                                        @else
                                            <span class="font-normal text-ink-muted">(optional)</span>
                                        @endif
                                    </label>
                                    <p id="mapping-{{ $field }}-help" class="form-help">{{ $definition['help'] }}</p>
                                </div>
                                <div>
                                    <select
                                        id="mapping-{{ $field }}"
                                        name="mapping[{{ $field }}]"
                                        class="form-control"
                                        @required($definition['required'])
                                        @error("mapping.{$field}") aria-invalid="true" @enderror
                                        aria-describedby="mapping-{{ $field }}-help @error("mapping.{$field}") mapping-{{ $field }}-error @enderror"
                                    >
                                        <option value="">{{ $definition['required'] ? 'Choose a source column' : 'Not included' }}</option>
                                        @foreach ($inspection['headers'] as $header)
                                            <option
                                                value="{{ $header }}"
                                                @selected(old("mapping.{$field}", $suggestedMapping[$field] ?? '') === $header)
                                            >
                                                {{ $header !== '' ? $header : 'Unnamed column' }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @error("mapping.{$field}")
                                        <p id="mapping-{{ $field }}-error" class="form-error" aria-live="polite">{{ $message }}</p>
                                    @enderror
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endunless

                <div class="alert alert-warning" role="note">
                    You can review the results before importing. Products and stock stay unchanged until you confirm.
                </div>

                <div class="import-actions">
                    <a href="{{ route('app.products.import.form') }}" class="btn-secondary">Cancel</a>
                    <button type="submit" class="btn-primary">
                        Validate and review
                        <x-lucide name="arrow-right" class="h-4 w-4" />
                    </button>
                </div>
            </form>
        </section>
    </div>
</x-layouts.app>

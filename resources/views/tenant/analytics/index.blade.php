@php
    $forecastProducts = collect($forecastableProducts)
        ->sortByDesc(fn ($product) => (int) ($product['total_sold'] ?? 0))
        ->values();
    $fsiRows = collect($fsiData['fast'])
        ->concat($fsiData['slow'])
        ->concat($fsiData['dead']);
    $tenantName = function_exists('tenancy') && tenancy()->initialized
        ? trim((string) tenant('shop_name'))
        : '';
@endphp

<x-layouts.app title="Sales analytics and demand forecast">
    <div
        id="analytics-page"
        class="page-shell"
        data-forecast-enabled="{{ $forecastProducts->isNotEmpty() ? 'true' : 'false' }}"
        data-forecast-url="{{ route('app.analytics.forecast') }}"
    >
        <header class="service-analytics-heading">
            <div>
                <p class="service-analytics-context">Product performance and demand planning</p>
                <h1 class="page-heading mt-1">Sales analytics and demand forecast</h1>
                <p class="page-subheading">
                    Compare Prophet and SARIMA forecasts, then review how products moved during the last 30 days.
                </p>
            </div>

            <p class="service-analytics-period">
                <x-lucide name="bar-chart-3" class="h-4 w-4 shrink-0" />
                <span>Movement window: last 30 days</span>
            </p>
        </header>

        <article class="service-record" aria-label="Product analytics record">
            <dl class="service-summary-band" aria-label="Current product analytics summary">
                <div class="service-summary-lead">
                    <dt class="service-summary-label">Forecast-ready products</dt>
                    <dd class="service-summary-value">{{ $forecastProducts->count() }}</dd>
                    <dd class="service-summary-copy">Available for on-demand model comparison</dd>
                </div>
                <div class="service-summary-stat">
                    <dt class="service-summary-label">Fast moving</dt>
                    <dd class="service-summary-value">{{ count($fsiData['fast']) }}</dd>
                    <dd class="service-summary-copy">50 or more units sold</dd>
                </div>
                <div class="service-summary-stat" data-tone="attention">
                    <dt class="service-summary-label">Slow moving</dt>
                    <dd class="service-summary-value">{{ count($fsiData['slow']) }}</dd>
                    <dd class="service-summary-copy">1 to 49 units sold</dd>
                </div>
                <div class="service-summary-stat" data-tone="attention">
                    <dt class="service-summary-label">Dead stock</dt>
                    <dd class="service-summary-value">{{ count($fsiData['dead']) }}</dd>
                    <dd class="service-summary-copy">No recorded sales</dd>
                </div>
            </dl>

            <section class="service-record-section" aria-labelledby="forecast-workbench-heading">
                <div class="service-section-heading">
                    <div>
                        <h2 id="forecast-workbench-heading">Generate a product forecast</h2>
                        <p>
                            Select one product. MAGJP compares Prophet and SARIMA, then uses the model with the lowest mean absolute error.
                        </p>
                    </div>
                    <span class="service-record-tag">On demand</span>
                </div>

                @if ($forecastProducts->isNotEmpty())
                    <div class="service-workbench-grid">
                        <div class="min-w-0 space-y-3">
                            <div class="field-group">
                                <label for="product-search" class="form-label">Search products</label>
                                <input
                                    id="product-search"
                                    class="form-control w-full"
                                    type="search"
                                    inputmode="search"
                                    autocomplete="off"
                                    placeholder="Search by product name or SKU"
                                    aria-describedby="product-search-help product-match-count"
                                    aria-controls="product-list"
                                >
                                <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1">
                                    <p id="product-search-help" class="form-help">
                                        Products with more recorded sales appear first.
                                    </p>
                                    <p id="product-match-count" class="form-help tabular-data" aria-live="polite"></p>
                                </div>
                            </div>

                            <div class="service-product-list">
                                <div class="service-product-list-header">
                                    <p class="text-app-label text-ink">Choose a product</p>
                                    <p class="text-app-body-sm text-ink-muted">
                                        {{ $forecastProducts->count() }} available
                                    </p>
                                </div>

                                <ul id="product-list" class="max-h-72 overflow-y-auto overscroll-contain" aria-label="Forecastable products">
                                    @foreach ($forecastProducts as $product)
                                        @php
                                            $productName = trim((string) ($product['name'] ?? 'Unnamed product'));
                                            $productSku = trim((string) ($product['sku'] ?? ''));
                                            $productLabel = $productSku !== ''
                                                ? $productName.' - '.$productSku
                                                : $productName;
                                            $totalSold = max(0, (int) ($product['total_sold'] ?? 0));
                                        @endphp

                                        <li class="product-row border-t border-divider first:border-t-0">
                                            <button
                                                type="button"
                                                class="product-item flex min-h-control w-full min-w-0 items-center justify-between gap-4 px-3 py-2 text-left text-ink transition duration-state hover:bg-surface-subtle focus-visible:relative sm:px-4"
                                                data-product-id="{{ $product['id'] ?? '' }}"
                                                data-product-label="{{ $productLabel }}"
                                                aria-pressed="false"
                                            >
                                                <span class="min-w-0">
                                                    <span class="block break-words text-app-label">{{ $productName }}</span>
                                                    <span class="mt-0.5 block break-words text-app-body-sm text-ink-muted">
                                                        {{ $productSku !== '' ? 'SKU '.$productSku : 'No SKU recorded' }}
                                                    </span>
                                                </span>
                                                <span class="shrink-0 text-right text-app-body-sm text-ink-muted">
                                                    <span class="block tabular-data text-app-data text-ink">{{ $totalSold }}</span>
                                                    sold
                                                </span>
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>

                                <div id="product-no-matches" class="empty-state m-3" role="status" hidden>
                                    <p class="empty-state-title">No matching products</p>
                                    <p class="empty-state-copy">Try a different product name or SKU.</p>
                                </div>
                            </div>
                        </div>

                        <aside class="service-method-panel" aria-labelledby="forecast-method-heading">
                            <h3 id="forecast-method-heading">What this forecast uses</h3>
                            <dl>
                                <div>
                                    <dt>History</dt>
                                    <dd>30 days of recorded product sales</dd>
                                </div>
                                <div>
                                    <dt>Models</dt>
                                    <dd>Prophet and SARIMA</dd>
                                </div>
                                <div>
                                    <dt>Selection rule</dt>
                                    <dd>Lowest mean absolute error, or MAE</dd>
                                </div>
                                <div>
                                    <dt>Output</dt>
                                    <dd>Up to seven daily predictions with available ranges</dd>
                                </div>
                            </dl>
                        </aside>
                    </div>

                    <div class="service-record-action-row">
                        <p id="selected-product" class="text-app-body-sm text-ink-muted" aria-live="polite">
                            Select a product to continue.
                        </p>
                        <button id="run-forecast" type="button" class="btn-primary w-full sm:w-auto" disabled>
                            <span id="run-forecast-label">Generate forecast</span>
                        </button>
                    </div>
                @else
                    <div class="empty-state">
                        <h3 class="empty-state-title">No products are ready to forecast</h3>
                        <p class="empty-state-copy">
                            There may not be enough sales history yet, or the forecasting service may be unavailable. Product movement remains available below.
                        </p>
                    </div>
                @endif
            </section>

            @if ($forecastProducts->isNotEmpty())
                <div id="forecast-loading" class="service-record-section service-record-section-divided" role="status" aria-live="polite" hidden>
                    <div class="alert alert-info">
                        <p class="text-app-label">Generating forecast</p>
                        <p class="mt-1">Both models are running. This request can take up to two minutes.</p>
                    </div>
                </div>

                <div id="forecast-error" class="service-record-section service-record-section-divided" role="alert" hidden>
                    <div class="alert alert-danger">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <p class="text-app-label">Forecast unavailable</p>
                                <p id="forecast-error-message" class="mt-1"></p>
                            </div>
                            <button id="retry-forecast" type="button" class="btn-secondary w-full shrink-0 sm:w-auto">
                                Try again
                            </button>
                        </div>
                    </div>
                </div>

                <section id="forecast-empty" class="service-record-section service-record-section-divided" aria-labelledby="forecast-result-empty-heading">
                    <div class="empty-state">
                        <h2 id="forecast-result-empty-heading" class="empty-state-title">Forecast results will appear here</h2>
                        <p class="empty-state-copy">
                            Choose a product above, then generate a forecast to compare model accuracy and review exact daily values.
                        </p>
                    </div>
                </section>

                <section id="forecast-results" class="service-record-section service-record-section-divided" aria-labelledby="forecast-results-heading" hidden>
                    <div class="service-section-heading">
                        <div class="min-w-0">
                            <h2 id="forecast-results-heading" class="break-words">Forecast results</h2>
                            <p id="forecast-generated-at"></p>
                        </div>
                        <span id="forecast-result-status" class="status-badge status-success self-start">Current result</span>
                    </div>

                    <div class="space-y-6">
                        <div id="forecast-stale" class="alert alert-warning" role="status" aria-live="polite" hidden>
                            <p class="text-app-label">Results may be outdated</p>
                            <p id="forecast-stale-message" class="mt-1"></p>
                        </div>

                        <div class="grid min-w-0 gap-6 lg:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)]">
                            <section class="surface-inset p-4" aria-labelledby="tomorrow-heading">
                                <h3 id="tomorrow-heading" class="text-app-label text-ink-muted">Next-day demand</h3>
                                <p id="tomorrow-forecast" class="mt-2 text-app-headline tabular-data text-ink">0 units</p>
                                <p id="tomorrow-range" class="mt-2 text-app-body-sm text-ink-muted"></p>
                                <p id="tomorrow-model" class="mt-1 text-app-body-sm text-ink-muted"></p>
                            </section>

                            <section class="min-w-0" aria-labelledby="model-comparison-heading">
                                <h3 id="model-comparison-heading" class="text-app-title text-ink">Model accuracy comparison</h3>
                                <p class="mt-1 text-app-body-sm text-ink-muted">
                                    Lower MAE means predictions were closer to recorded sales.
                                </p>

                                <div class="table-region mt-3">
                                    <table class="table-soft min-w-[32rem]">
                                        <caption class="sr-only">Prophet and SARIMA mean absolute error comparison</caption>
                                        <thead>
                                            <tr>
                                                <th scope="col">Model</th>
                                                <th scope="col" data-numeric>MAE</th>
                                                <th scope="col">Result</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr>
                                                <th scope="row" class="px-4 py-3 text-left text-app-label text-ink">Prophet</th>
                                                <td id="prophet-mae" class="numeric-cell">0.00</td>
                                                <td id="prophet-result">Comparison model</td>
                                            </tr>
                                            <tr>
                                                <th scope="row" class="px-4 py-3 text-left text-app-label text-ink">SARIMA</th>
                                                <td id="sarima-mae" class="numeric-cell">0.00</td>
                                                <td id="sarima-result">Comparison model</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                                <p id="winner-summary" class="mt-3 text-app-body-sm text-ink" aria-live="polite"></p>
                            </section>
                        </div>

                        <section aria-labelledby="seven-day-heading">
                            <h3 id="seven-day-heading" class="text-app-title text-ink">Seven-day demand outlook</h3>
                            <p id="forecast-text-summary" class="mt-1 max-w-copy text-app-body-sm text-ink-muted"></p>

                            <div class="table-region mt-3">
                                <table class="table-soft min-w-[34rem]">
                                    <caption class="sr-only">Exact daily demand forecast from the selected model</caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">Date</th>
                                            <th scope="col" data-numeric>Expected units</th>
                                            <th scope="col" data-numeric>Prediction range</th>
                                        </tr>
                                    </thead>
                                    <tbody id="forecast-table"></tbody>
                                </table>
                            </div>
                        </section>

                        <section class="border-t border-divider pt-5" aria-labelledby="forecast-chart-heading">
                            <h3 id="forecast-chart-heading" class="text-app-title text-ink">Forecast trend</h3>
                            <p class="mt-1 text-app-body-sm text-ink-muted">
                                Visual comparison only. Use the preceding table for exact selected-model values.
                            </p>
                            <div class="relative mt-4 h-64 min-w-0 sm:h-72 lg:h-80">
                                <canvas
                                    id="forecast-chart"
                                    role="img"
                                    aria-label="Seven-day demand forecast chart. Exact values are available in the preceding table."
                                >
                                    Seven-day demand forecast. Exact values are available in the preceding table.
                                </canvas>
                                <div id="forecast-chart-unavailable" class="empty-state" hidden>
                                    <p class="empty-state-title">Chart unavailable</p>
                                    <p class="empty-state-copy">Exact forecast values remain available in the table above.</p>
                                </div>
                            </div>
                        </section>
                    </div>
                </section>
            @endif

            <section class="service-record-section service-record-section-divided" aria-labelledby="fsi-heading">
                <div class="service-section-heading">
                    <div>
                        <h2 id="fsi-heading">30-day product movement</h2>
                        <p>
                            Fast moving means 50 or more units sold, slow moving means 1 to 49, and dead stock means no recorded sales.
                        </p>
                    </div>
                    <span class="service-record-tag">{{ $fsiRows->count() }} products</span>
                </div>

                @if ($fsiRows->isNotEmpty())
                    <div class="divide-y divide-divider border-y border-divider sm:hidden">
                        @foreach ($fsiRows as $product)
                            @php
                                $fsiStatus = match ($product->fsi_class) {
                                    'Fast Moving' => 'active',
                                    'Slow Moving' => 'pending',
                                    default => 'failed',
                                };
                            @endphp
                            <article class="space-y-3 py-4">
                                <div class="flex min-w-0 items-start justify-between gap-3">
                                    <h3 class="min-w-0 break-words text-app-label text-ink">{{ $product->name }}</h3>
                                    <x-badge :status="$fsiStatus" class="shrink-0">{{ $product->fsi_class }}</x-badge>
                                </div>
                                <p class="text-app-body-sm text-ink-muted">
                                    <span class="tabular-data text-app-data text-ink">{{ $product->velocity }}</span>
                                    units sold in 30 days
                                </p>
                            </article>
                        @endforeach
                    </div>

                    <div class="hidden max-w-full overflow-x-auto sm:block">
                        <table class="table-soft min-w-[38rem]">
                            <caption class="sr-only">Product movement classification for the last 30 days</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Product</th>
                                    <th scope="col" data-numeric>Units sold in 30 days</th>
                                    <th scope="col">Classification</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($fsiRows as $product)
                                    @php
                                        $fsiStatus = match ($product->fsi_class) {
                                            'Fast Moving' => 'active',
                                            'Slow Moving' => 'pending',
                                            default => 'failed',
                                        };
                                    @endphp
                                    <tr>
                                        <th scope="row" class="px-4 py-3 text-left text-app-label text-ink">
                                            {{ $product->name }}
                                        </th>
                                        <td class="numeric-cell">{{ $product->velocity }}</td>
                                        <td>
                                            <x-badge :status="$fsiStatus">{{ $product->fsi_class }}</x-badge>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="empty-state">
                        <h3 class="empty-state-title">No products to classify</h3>
                        <p class="empty-state-copy">
                            Product movement will appear after products are added. Sales from the last 30 days determine each classification.
                        </p>
                    </div>
                @endif
            </section>

            <footer class="service-record-footer">
                <span>{{ $tenantName !== '' ? $tenantName : 'Shop workspace' }}</span>
                <span>Product analytics record</span>
            </footer>
        </article>
    </div>
</x-layouts.app>

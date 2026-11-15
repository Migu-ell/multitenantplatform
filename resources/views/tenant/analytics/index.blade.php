<x-layouts.app title="Analytics">
    @php
        $navigationQuery = ['product_q' => $productSearch, 'movement_q' => $movementSearch, 'movement_per_page' => $movementPerPage, 'movement' => $movementClass, 'reorder_q' => $reorderSearch, 'reorder_per_page' => $reorderPerPage, 'reorder' => $reorderClass];
        $movementLabels = ['all' => 'All products', 'fast' => 'Fast moving', 'slow' => 'Slow moving', 'dead' => 'Dead stock'];
        $reorderLabels = ['all' => 'All tracked', 'out' => 'Out of stock', 'reorder' => 'Reorder needed', 'above' => 'Above point'];
    @endphp
    <div class="page-shell max-w-7xl forecast-workspace">
        <header class="workspace-hero workspace-hero-copy rounded-2xl bg-slate-950 px-4 py-5 text-white sm:px-5 lg:px-6">
            <h1 class="text-xl font-semibold sm:text-2xl">Analytics</h1>
            <p class="workspace-mobile-redundant mt-1 text-sm text-slate-200">Review reorder alerts, stock movement, and demand forecasts.</p>
        </header>

        <section id="demand-forecasting" class="surface-panel scroll-mt-4 p-4 sm:p-6" aria-labelledby="demand-heading">
            <h2 id="demand-heading" class="section-heading">Demand forecast</h2>
            @if (! $forecastEnabled)
                <div class="mt-4 flex items-start gap-3 rounded-lg bg-slate-50 p-4 text-slate-700" role="status">
                    <x-lucide name="chart-line" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                    <div>
                        <p class="font-semibold text-slate-900">Forecasting is currently unavailable.</p>
                        <p class="mt-1 text-sm">You can still review reorder alerts and stock movement below.</p>
                    </div>
                </div>
            @else
                <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="section-description !mt-0">The next seven days of demand for up to 10 recent top sellers across your shop.</p>
                    <button id="run-forecast" type="button" class="btn-primary shrink-0">Generate forecasts</button>
                </div>
                <p class="mt-3 text-sm text-slate-600">Products are ranked by units sold in the last 30 complete days. Each needs 56 complete history days and sales on at least 14 days. Missing recorded sales count as zero; stockouts and incomplete imports can affect an estimate.</p>
                <p id="forecast-status" role="status" aria-live="polite" class="mt-4 text-sm text-slate-700">Generate forecasts to see your recent top sellers.</p>
                <div id="forecast-error" role="alert" class="hidden mt-4 alert alert-danger"></div>
                <div id="forecast-results" class="hidden mt-6 grid gap-5 border-t border-slate-200 pt-5 lg:grid-cols-[minmax(16rem,20rem)_minmax(0,1fr)]">
                    <section aria-labelledby="recent-sellers-heading" class="min-w-0">
                        <h3 id="recent-sellers-heading" class="font-semibold text-slate-900">Recent top sellers</h3>
                        <p id="forecast-period" class="mt-1 text-xs text-slate-600"></p>
                        <label for="forecast-product-search" class="form-label mt-4">Find a top seller</label>
                        <input id="forecast-product-search" type="search" maxlength="100" autocomplete="off" placeholder="Name or SKU in this list" class="form-control mt-1 w-full">
                        <ul id="product-list" class="mt-3 max-h-[32rem] overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-200" aria-label="Recent top sellers"></ul>
                        <p id="forecast-list-footer" class="mt-2 text-xs text-slate-600"></p>
                    </section>
                    <section id="forecast-detail" class="hidden min-w-0 rounded-lg border border-slate-200 bg-white" aria-labelledby="selected-product">
                        <div class="flex flex-wrap items-start justify-between gap-2 border-b border-slate-200 p-4 sm:p-5">
                            <div><h3 id="selected-product" class="font-semibold text-slate-900"></h3><p id="selected-sku" class="mt-1 text-xs text-slate-600"></p></div>
                            <span id="selected-rank" class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-700"></span>
                        </div>
                        <div class="p-4 sm:p-5">
                            <h4 class="font-semibold text-slate-900">Actual sales and seven-day forecast</h4>
                            <p id="history-summary" class="mt-1 text-sm text-slate-600"></p>
                            <p id="forecast-window" class="mt-4 text-sm font-semibold text-slate-900"></p>
                            <div class="mt-2 flex flex-wrap items-center gap-x-5 gap-y-2 text-xs text-slate-700" aria-label="Chart legend">
                                <span class="inline-flex items-center gap-2"><span class="inline-block w-6 border-t-2 border-slate-600" aria-hidden="true"></span>Actual sales · solid</span>
                                <span class="inline-flex items-center gap-2"><span class="inline-block w-6 border-t-2 border-dashed border-emerald-700" aria-hidden="true"></span>Forecast · dashed</span>
                                <span id="range-legend" class="hidden items-center gap-2"><span class="inline-block h-3 w-6 bg-emerald-700/20" aria-hidden="true"></span>Possible sales range</span>
                            </div>
                            <div id="forecast-chart-wrap" class="mt-3 min-w-0">
                                <svg id="history-chart" class="block h-[290px] w-full touch-pan-y sm:h-[320px]" viewBox="0 0 600 320" role="img" tabindex="0" aria-labelledby="history-chart-title history-chart-desc"><title id="history-chart-title">Actual daily sales and seven-day forecast</title><desc id="history-chart-desc">Use arrow keys to inspect each date, or open the daily data table.</desc></svg>
                            </div>
                            <div class="mt-2 grid gap-3 rounded-lg bg-teal-50 p-3 sm:grid-cols-[minmax(10rem,1fr)_minmax(0,1.5fr)] sm:items-center sm:p-4">
                                <div><label for="forecast-day-select" class="block text-xs font-medium text-teal-900">Inspect a day</label><select id="forecast-day-select" class="form-control mt-1 w-full min-h-11"></select></div>
                                <div aria-live="polite"><p id="forecast-target-label" class="text-sm font-medium text-teal-900"></p><p id="tomorrow-forecast" class="mt-1 text-xl font-semibold tabular-nums text-slate-900"></p><p id="tomorrow-range" class="mt-1 text-xs text-teal-800"></p></div>
                            </div>
                            <p id="chart-day" class="sr-only" aria-live="polite"></p>
                            <p id="history-note" class="mt-3 text-xs text-slate-600"></p>
                            <details id="daily-data" class="mt-4 rounded-lg border border-slate-200 p-3"><summary class="w-fit cursor-pointer font-medium text-teal-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">View daily sales and forecast data</summary><div class="mt-3 max-h-72 overflow-auto" tabindex="0" role="region" aria-label="Daily sales and forecast data"><table class="table-soft w-full min-w-[28rem] text-sm"><caption class="sr-only">Actual and estimated daily units with available ranges</caption><thead><tr><th scope="col">Date</th><th scope="col">Type</th><th scope="col" class="numeric-cell">Units</th><th scope="col" class="numeric-cell">Range</th></tr></thead><tbody id="daily-table-body"></tbody></table></div></details>
                        </div>
                    </section>
                </div>
            @endif
        </section>

        <section id="reorder-alerts" class="surface-panel scroll-mt-4 p-4 sm:p-6" aria-labelledby="reorder-heading">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 id="reorder-heading" class="section-heading">Reorder alerts</h2>
                    <p class="section-description">Current stock compared with the reorder point you set in Inventory.</p>
                </div>
                <p class="text-sm text-slate-600">{{ number_format($reorderCounts['out'] + $reorderCounts['reorder']) }} need attention</p>
            </div>
            <nav aria-label="Reorder status" class="mt-5 grid grid-cols-2 gap-2 lg:grid-cols-4">
                @foreach ($reorderLabels as $key => $label)
                    <a href="{{ route('app.analytics.index', array_merge($navigationQuery, ['reorder' => $key])).'#reorder-alerts' }}" @if ($reorderClass === $key) aria-current="page" @endif class="flex min-h-11 items-center justify-between gap-2 rounded-lg border px-3 py-3 text-sm font-semibold transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700 {{ $reorderClass === $key ? 'border-teal-700 bg-teal-50 text-teal-900' : 'border-slate-200 bg-white text-slate-700 hover:border-slate-400 hover:bg-slate-50' }}">
                        <span>{{ $label }}</span><span class="tabular-nums">{{ number_format($reorderCounts[$key]) }}</span>
                    </a>
                @endforeach
            </nav>
            <p class="mt-3 text-sm text-slate-600">Out of stock: zero or less. Reorder needed: positive stock at or below the point. Above point: stock exceeds the point.</p>
            <form method="GET" action="{{ route('app.analytics.index') }}#reorder-alerts" role="search" aria-label="Reorder alert products" class="mt-5 flex flex-wrap items-end gap-3">
                <input type="hidden" name="reorder" value="{{ $reorderClass }}">
                <input type="hidden" name="movement" value="{{ $movementClass }}">
                @if ($movementSearch !== '')<input type="hidden" name="movement_q" value="{{ $movementSearch }}">@endif
                <input type="hidden" name="movement_per_page" value="{{ $movementPerPage }}">
                <div class="w-full min-w-0 flex-none sm:flex-1 sm:max-w-lg">
                    <label for="reorder-search" class="form-label">Search reorder alerts</label>
                    <input id="reorder-search" name="reorder_q" type="search" maxlength="100" value="{{ $reorderSearch }}" placeholder="Search product name or SKU" class="form-control w-full">
                </div>
                <div>
                    <label for="reorder-per-page" class="form-label">Rows per page</label>
                    <select id="reorder-per-page" name="reorder_per_page" class="form-control w-28">
                        @foreach ([10, 15, 25, 50] as $size)<option value="{{ $size }}" @selected($reorderPerPage === $size)>{{ $size }}</option>@endforeach
                    </select>
                </div>
                <button type="submit" class="btn-secondary">Apply filters</button>
                @if ($reorderSearch !== '')<a href="{{ route('app.analytics.index', array_diff_key($navigationQuery, ['reorder_q' => true])).'#reorder-alerts' }}" class="btn-ghost">Clear search</a>@endif
            </form>
            <div class="mt-4 max-w-full overflow-x-auto" tabindex="0" role="region" aria-label="Reorder alert results">
                <ul class="divide-y divide-slate-200 sm:hidden" aria-label="Reorder alert product list">
                    @forelse ($reorderProducts as $product)
                        @php
                            $status = $product->stock <= 0 ? 'Out of stock' : ($product->stock <= $product->low_stock_threshold ? 'Reorder needed' : 'Above point');
                            $badgeClass = match ($status) { 'Out of stock' => 'bg-rose-50 text-rose-900', 'Reorder needed' => 'bg-amber-50 text-amber-900', default => 'bg-emerald-50 text-emerald-900' };
                        @endphp
                        <li class="py-4">
                            <p class="break-words font-medium text-slate-900">{{ $product->name }}</p>
                            <p class="mt-1 text-xs text-slate-600">{{ $product->sku ?? 'No SKU' }}</p>
                            <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-slate-700">
                                <span>Stock <strong class="tabular-nums">{{ number_format($product->stock) }}</strong></span>
                                <span>Point <strong class="tabular-nums">{{ number_format($product->low_stock_threshold) }}</strong></span>
                                <span class="rounded-full px-2 py-1 text-xs font-medium {{ $badgeClass }}">{{ $status }}</span>
                            </div>
                            <a href="{{ route('app.products.edit', $product->id) }}" class="mt-2 inline-flex min-h-11 items-center text-sm font-semibold text-teal-800 underline underline-offset-2 hover:text-teal-950 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">Edit product</a>
                        </li>
                    @empty
                        <li class="py-6 text-sm text-slate-600">No matching products. Try another name, SKU, or status.</li>
                    @endforelse
                </ul>
                <table class="table-soft hidden min-w-[640px] w-full sm:table">
                    <thead><tr><th scope="col">Product</th><th scope="col" class="numeric-cell">Current stock</th><th scope="col" class="numeric-cell">Reorder point</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
                    <tbody>
                        @forelse ($reorderProducts as $product)
                            @php
                                $status = $product->stock <= 0 ? 'Out of stock' : ($product->stock <= $product->low_stock_threshold ? 'Reorder needed' : 'Above point');
                                $badgeClass = match ($status) { 'Out of stock' => 'bg-rose-50 text-rose-900', 'Reorder needed' => 'bg-amber-50 text-amber-900', default => 'bg-emerald-50 text-emerald-900' };
                            @endphp
                            <tr>
                                <td class="min-w-[180px] max-w-md"><span class="break-words font-medium">{{ $product->name }}</span><span class="mt-1 block text-xs text-slate-600">{{ $product->sku ?? 'No SKU' }}</span></td>
                                <td class="numeric-cell">{{ number_format($product->stock) }}</td>
                                <td class="numeric-cell">{{ number_format($product->low_stock_threshold) }}</td>
                                <td><span class="inline-flex whitespace-nowrap rounded-full px-2 py-1 text-xs font-medium {{ $badgeClass }}">{{ $status }}</span></td>
                                <td><a href="{{ route('app.products.edit', $product->id) }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-teal-800 underline underline-offset-2 hover:text-teal-950 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">Edit product</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="py-8"><p class="font-semibold">No matching products</p><p class="mt-1 text-slate-600">Try another name, SKU, or status.</p></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-5 overflow-x-auto border-t border-slate-200 pt-4">
                <x-analytics-pagination :paginator="$reorderProducts" label="Reorder alert pages" />
            </div>
        </section>

        <section id="stock-movement" class="surface-panel scroll-mt-4 p-4 sm:p-6" aria-labelledby="stock-heading">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 id="stock-heading" class="section-heading">Stock movement</h2>
                    <p class="section-description">Active products with tracked stock, grouped by recorded units sold in the last 30 days.</p>
                </div>
                <div class="flex flex-wrap items-center gap-3 text-sm">
                    <span class="text-slate-600">{{ number_format(array_sum($stockCounts)) }} tracked products</span>
                    <a href="{{ route('app.settings.index') }}#stock-movement-settings" class="inline-flex min-h-11 items-center font-semibold text-teal-700 underline underline-offset-4 hover:text-teal-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">Change threshold</a>
                </div>
            </div>
            <nav aria-label="Stock movement classification" class="mt-5 grid grid-cols-2 gap-2 lg:grid-cols-4">
                @foreach ($movementLabels as $key => $label)
                    @php
                        $count = $key === 'all' ? array_sum($stockCounts) : $stockCounts[$key];
                        $rule = match ($key) { 'fast' => number_format($movementThreshold).'+ units sold', 'slow' => '1–'.number_format($movementThreshold - 1).' units sold', 'dead' => 'No recorded sales', default => 'All classifications' };
                    @endphp
                    <a href="{{ route('app.analytics.index', array_merge($navigationQuery, ['movement' => $key])).'#stock-movement' }}" @if ($movementClass === $key) aria-current="page" @endif class="flex min-w-0 flex-col gap-1 rounded-lg border px-3 py-3 transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700 {{ $movementClass === $key ? 'border-teal-700 bg-teal-50 text-teal-900' : 'border-slate-200 bg-white text-slate-700 hover:border-slate-400 hover:bg-slate-50' }}">
                        <span class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1 text-sm font-semibold"><span>{{ $label }}</span><span class="tabular-nums">{{ number_format($count) }}</span></span>
                        <span class="text-xs">{{ $rule }}</span>
                    </a>
                @endforeach
            </nav>
            <p class="mt-3 text-sm text-slate-600">Dead stock here means no recorded sales in this period; it does not prove that an item is obsolete.</p>
            <form method="GET" action="{{ route('app.analytics.index') }}#stock-movement" role="search" aria-label="Stock movement products" class="mt-5 flex flex-wrap items-end gap-3">
                <input type="hidden" name="movement" value="{{ $movementClass }}">
                @if ($productSearch !== '')<input type="hidden" name="product_q" value="{{ $productSearch }}">@endif
                <input type="hidden" name="reorder" value="{{ $reorderClass }}">
                @if ($reorderSearch !== '')<input type="hidden" name="reorder_q" value="{{ $reorderSearch }}">@endif
                <input type="hidden" name="reorder_per_page" value="{{ $reorderPerPage }}">
                <div class="w-full min-w-0 flex-none sm:flex-1 sm:max-w-lg">
                    <label for="movement-search" class="form-label">Search stock movement</label>
                    <input id="movement-search" name="movement_q" type="search" maxlength="100" value="{{ $movementSearch }}" placeholder="Search product name or SKU" class="form-control w-full">
                </div>
                <div>
                    <label for="movement-per-page" class="form-label">Rows per page</label>
                    <select id="movement-per-page" name="movement_per_page" class="form-control w-28">
                        @foreach ([10, 15, 25, 50] as $size)<option value="{{ $size }}" @selected($movementPerPage === $size)>{{ $size }}</option>@endforeach
                    </select>
                </div>
                <button type="submit" class="btn-secondary">Apply filters</button>
                @if ($movementSearch !== '')<a href="{{ route('app.analytics.index', array_diff_key($navigationQuery, ['movement_q' => true])).'#stock-movement' }}" class="btn-ghost">Clear search</a>@endif
            </form>
            <div class="mt-4 max-w-full overflow-x-auto" tabindex="0" role="region" aria-label="Stock movement results">
                <ul class="divide-y divide-slate-200 sm:hidden" aria-label="Stock movement product list">
                    @forelse ($stockMovement as $product)
                        <li class="py-4">
                            <p class="break-words font-medium text-slate-900">{{ $product->name }}</p>
                            <p class="mt-1 text-xs text-slate-600">{{ $product->sku ?? 'No SKU' }}</p>
                            <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm text-slate-700">
                                <span><span class="font-semibold tabular-nums">{{ number_format($product->velocity) }}</span> units sold</span>
                                <span class="whitespace-nowrap rounded-full bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700">{{ $product->fsi_class }}</span>
                            </div>
                        </li>
                    @empty
                        <li class="py-6 text-sm text-slate-600">No matching products. Try another name, SKU, or classification.</li>
                    @endforelse
                </ul>
                <table class="table-soft hidden min-w-[560px] w-full sm:table">
                    <thead><tr><th scope="col">Product</th><th scope="col" class="numeric-cell">Units sold (30 days)</th><th scope="col">Classification</th></tr></thead>
                    <tbody>
                        @forelse ($stockMovement as $product)
                            @php
                                $badgeClass = match ($product->fsi_class) { 'Fast Moving' => 'bg-emerald-50 text-emerald-900', 'Slow Moving' => 'bg-amber-50 text-amber-900', default => 'bg-slate-100 text-slate-700' };
                            @endphp
                            <tr>
                                <td class="min-w-[200px] max-w-md"><span class="break-words font-medium">{{ $product->name }}</span><span class="mt-1 block text-xs text-slate-600">{{ $product->sku ?? 'No SKU' }}</span></td>
                                <td class="numeric-cell">{{ number_format($product->velocity) }}</td>
                                <td><span class="inline-flex whitespace-nowrap rounded-full px-2 py-1 text-xs font-medium {{ $badgeClass }}">{{ $product->fsi_class }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="py-8"><p class="font-semibold">No matching products</p><p class="mt-1 text-slate-600">Try another name, SKU, or classification.</p></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="stock-movement-pagination mt-5 overflow-x-auto border-t border-slate-200 pt-4">
                <x-analytics-pagination :paginator="$stockMovement" label="Stock movement pages" />
            </div>
        </section>
    </div>
    @if ($forecastEnabled)
        <div id="forecast-config" data-url="{{ route('app.analytics.forecast') }}" data-status-url="{{ route('app.analytics.forecast.status', ['batchId' => '__BATCH_ID__']) }}"></div>
        @vite('resources/js/analytics-forecast.js')
    @endif
</x-layouts.app>

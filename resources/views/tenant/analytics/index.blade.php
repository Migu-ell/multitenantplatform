<x-layouts.app>
    <div class="max-w-7xl mx-auto space-y-8">
        <div>
            <h1 class="text-3xl font-bold text-gray-900">Analytics & Forecasting</h1>
            <p class="text-gray-600 mt-2">Demand forecasting and FSI classification insights.</p>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div class="lg:col-span-2">
                <x-card title="Demand Forecasting">
                    @if(! ($forecastEnabled ?? true))
                        <p class="mb-4 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700" role="status">
                            Forecasting is currently unavailable. Stock movement reports remain available below.
                        </p>
                    @endif
                    @php
                        $topProducts = collect($forecastableProducts)
                            ->sortByDesc(function ($item) {
                                return $item['total_sold'] ?? 0;
                            })
                            ->take(10);
                    @endphp
                    <div class="space-y-6">
                        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                            <div class="lg:col-span-2 space-y-4">
                                <div>
                                    <label for="product-search" class="block text-sm font-medium text-gray-700 mb-2">
                                        Search products
                                    </label>
                                    <input id="product-search" type="text"
                                           placeholder="Search by name or SKU"
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-green-500" />
                                    <p class="text-xs text-gray-500 mt-2">
                                        Forecasts use 30 days of sales history from your ML service.
                                    </p>
                                </div>

                                <div class="rounded-lg border border-gray-200 overflow-hidden">
                                    <div class="bg-gray-50 px-4 py-2 text-xs text-gray-600">
                                        Select a product
                                    </div>
                                    <div id="product-list" class="max-h-60 overflow-y-auto divide-y divide-gray-100">
                                        @forelse ($forecastableProducts as $product)
                                            @php
                                                $productLabel = trim(($product['name'] ?? 'Unnamed Product') .
                                                    ((isset($product['sku']) && $product['sku']) ? ' - ' . $product['sku'] : ''));
                                            @endphp
                                            <button type="button"
                                                    class="product-item w-full text-left px-4 py-3 hover:bg-green-50"
                                                    data-product-id="{{ $product['id'] ?? '' }}"
                                                    data-product-label="{{ $productLabel }}">
                                                <div class="flex items-center justify-between">
                                                    <span class="text-sm font-medium text-gray-900">{{ $productLabel }}</span>
                                                    <span class="text-xs text-gray-500">{{ $product['total_sold'] ?? 0 }} sold</span>
                                                </div>
                                            </button>
                                        @empty
                                            <div class="px-4 py-6 text-sm text-gray-500">No forecastable products.</div>
                                        @endforelse
                                    </div>
                                </div>

                                <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
                                    <p class="text-sm text-gray-600" id="selected-product">No product selected.</p>
                                    <x-button id="run-forecast" type="button" variant="primary" :disabled="! ($forecastEnabled ?? true)">
                                        Generate Forecast
                                    </x-button>
                                </div>
                            </div>

                            <div class="space-y-3">
                                <div class="text-sm font-semibold text-gray-900">Top 10 forecast picks</div>
                                <div class="space-y-2">
                                    @forelse ($topProducts as $product)
                                        @php
                                            $productLabel = trim(($product['name'] ?? 'Unnamed Product') .
                                                ((isset($product['sku']) && $product['sku']) ? ' - ' . $product['sku'] : ''));
                                        @endphp
                                        <button type="button"
                                                class="top-product-item w-full text-left px-3 py-2 rounded-lg border border-gray-200 hover:border-green-400 hover:bg-green-50"
                                                data-product-id="{{ $product['id'] ?? '' }}"
                                                data-product-label="{{ $productLabel }}">
                                            <div class="flex items-center justify-between">
                                                <span class="text-xs font-medium text-gray-900">{{ $productLabel }}</span>
                                                <span class="text-xs text-gray-500">{{ $product['total_sold'] ?? 0 }}</span>
                                            </div>
                                        </button>
                                    @empty
                                        <div class="text-xs text-gray-500">No products available.</div>
                                    @endforelse
                                </div>

                            </div>
                        </div>

                        <div id="forecast-loading" class="hidden rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm text-gray-600">
                            Training models... this can take up to 60 seconds.
                        </div>

                        <div id="forecast-error" class="hidden rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700"></div>

                        <div id="forecast-results" class="hidden space-y-6">
                            <div class="rounded-lg border border-green-200 bg-green-50 p-4">
                                <p class="text-sm font-medium text-green-700">Tomorrow's Forecast (Selected Model)</p>
                                <p id="tomorrow-forecast" class="text-2xl font-bold text-green-900 mt-1">--</p>
                                <p id="tomorrow-range" class="text-xs text-green-700 mt-1"></p>
                                <p id="tomorrow-model" class="text-xs text-green-700 mt-1"></p>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div class="rounded-lg border border-blue-200 bg-blue-50 p-4">
                                    <p class="text-sm font-medium text-blue-700">Prophet MAE</p>
                                    <p id="prophet-mae" class="text-2xl font-bold text-blue-900 mt-1">--</p>
                                    <p id="prophet-badge" class="text-xs text-blue-700 mt-1"></p>
                                </div>
                                <div class="rounded-lg border border-purple-200 bg-purple-50 p-4">
                                    <p class="text-sm font-medium text-purple-700">SARIMA MAE</p>
                                    <p id="sarima-mae" class="text-2xl font-bold text-purple-900 mt-1">--</p>
                                    <p id="sarima-badge" class="text-xs text-purple-700 mt-1"></p>
                                </div>
                            </div>

                            <div id="winner-banner" class="hidden rounded-lg border px-4 py-3 text-sm font-medium"></div>

                            <div class="rounded-lg border border-gray-200 bg-white p-4">
                                <div class="flex items-center justify-between">
                                    <p class="text-sm font-semibold text-gray-900">Next 7 days (rounded units)</p>
                                    <p class="text-xs text-gray-500">Point forecast with prediction interval</p>
                                </div>
                                <div class="overflow-x-auto mt-3">
                                    <table class="w-full text-sm">
                                        <thead class="border-b border-gray-200">
                                            <tr class="bg-gray-50">
                                                <th class="text-left py-2 px-3 font-semibold text-gray-700">Date</th>
                                                <th class="text-left py-2 px-3 font-semibold text-gray-700">Expected</th>
                                                <th class="text-left py-2 px-3 font-semibold text-gray-700">Range</th>
                                            </tr>
                                        </thead>
                                        <tbody id="forecast-table"></tbody>
                                    </table>
                                </div>
                            </div>

                            <div class="relative h-80">
                                <canvas id="forecastChart"></canvas>
                            </div>
                        </div>
                    </div>
                </x-card>
            </div>

            <div class="space-y-6">
                <x-stat-card
                    label="Fast Moving"
                    value="{{ count($fsiData['fast']) }}"
                    color="green"
                    icon='<svg class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24"><path d="M5 13l4 4L19 7"/></svg>'
                />
                <x-stat-card
                    label="Slow Moving"
                    value="{{ count($fsiData['slow']) }}"
                    color="yellow"
                    icon='<svg class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24"><path d="M12 6v6l4 2"/></svg>'
                />
                <x-stat-card
                    label="Dead Stock"
                    value="{{ count($fsiData['dead']) }}"
                    color="red"
                    icon='<svg class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12"/></svg>'
                />

                <x-card title="FSI Rules">
                    <div class="space-y-2 text-sm text-gray-600">
                        <p><span class="font-semibold text-gray-900">Fast Moving</span> - 50+ units in 30 days</p>
                        <p><span class="font-semibold text-gray-900">Slow Moving</span> - 1 to 49 units in 30 days</p>
                        <p><span class="font-semibold text-gray-900">Dead Stock</span> - no sales in 30 days</p>
                    </div>
                </x-card>
            </div>
        </div>

        <x-card title="FSI Classification">
            @php
                $fsiRows = collect($fsiData['fast'])
                    ->concat($fsiData['slow'])
                    ->concat($fsiData['dead']);
            @endphp
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-b border-gray-200">
                        <tr class="bg-gray-50">
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Product</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Units Sold (30d)</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Classification</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($fsiRows as $product)
                            @php
                                $badgeClass = $product->fsi_class === 'Fast Moving'
                                    ? 'bg-green-100 text-green-800'
                                    : ($product->fsi_class === 'Slow Moving'
                                        ? 'bg-yellow-100 text-yellow-800'
                                        : 'bg-red-100 text-red-800');
                            @endphp
                            <tr class="border-b border-gray-200 hover:bg-gray-50">
                                <td class="py-3 px-4 text-gray-900">{{ $product->name }}</td>
                                <td class="py-3 px-4 text-gray-600">{{ $product->velocity }}</td>
                                <td class="py-3 px-4">
                                    <span class="px-2 py-1 text-xs rounded-full {{ $badgeClass }}">
                                        {{ $product->fsi_class }}
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="py-8 text-center text-gray-500">
                                    No products found for FSI classification.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
    </div>

    <script>
        let forecastChart = null;
        let selectedProductId = null;
        let selectedProductLabel = '';

        const forecastUrl = @json(route('app.analytics.forecast'));

        const loadingEl = document.getElementById('forecast-loading');
        const errorEl = document.getElementById('forecast-error');
        const resultsEl = document.getElementById('forecast-results');
        const bannerEl = document.getElementById('winner-banner');
        const selectedProductEl = document.getElementById('selected-product');

        function setLoading(isLoading) {
            if (isLoading) {
                loadingEl.classList.remove('hidden');
            } else {
                loadingEl.classList.add('hidden');
            }
        }

        function setError(message) {
            errorEl.textContent = message;
            errorEl.classList.remove('hidden');
        }

        function clearError() {
            errorEl.textContent = '';
            errorEl.classList.add('hidden');
        }

        function setWinner(winner) {
            if (!winner) {
                bannerEl.classList.add('hidden');
                return;
            }

            const isProphet = winner === 'prophet';
            bannerEl.textContent = `${winner.toUpperCase()} has lower MAE for this product.`;
            bannerEl.className = `rounded-lg border px-4 py-3 text-sm font-medium ${isProphet ? 'bg-blue-50 text-blue-800 border-blue-200' : 'bg-purple-50 text-purple-800 border-purple-200'}`;
            bannerEl.classList.remove('hidden');
        }

        function selectProduct(productId, productLabel) {
            selectedProductId = productId;
            selectedProductLabel = productLabel || '';
            selectedProductEl.textContent = selectedProductLabel
                ? `Selected: ${selectedProductLabel}`
                : 'No product selected.';

            document.querySelectorAll('.product-item, .top-product-item').forEach((button) => {
                const isSelected = button.dataset.productId === selectedProductId;
                button.classList.toggle('bg-green-50', isSelected);
                button.classList.toggle('border-green-300', isSelected);
            });
        }

        async function runForecast() {
            const productId = selectedProductId;
            if (!productId) {
                setError('Please select a product to forecast.');
                return;
            }

            clearError();
            setLoading(true);
            resultsEl.classList.add('hidden');

            try {
                const response = await fetch(`${forecastUrl}?product_id=${encodeURIComponent(productId)}`);
                const data = await response.json();

                if (!response.ok || data.error) {
                    throw new Error(data.error || 'Forecast failed.');
                }

                const prophet = data.models?.prophet;
                const sarima = data.models?.sarima;

                if (!prophet || !sarima) {
                    throw new Error('Forecast response missing model data.');
                }

                document.getElementById('prophet-mae').textContent = Number(prophet.mae).toFixed(2);
                document.getElementById('sarima-mae').textContent = Number(sarima.mae).toFixed(2);

                const winner = data.winner || (prophet.mae <= sarima.mae ? 'prophet' : 'sarima');
                document.getElementById('prophet-badge').textContent = winner === 'prophet' ? 'Best MAE' : 'Higher MAE';
                document.getElementById('sarima-badge').textContent = winner === 'sarima' ? 'Best MAE' : 'Higher MAE';
                setWinner(winner);

                const prophetForecasts = prophet.forecasts || [];
                const sarimaForecasts = sarima.forecasts || [];

                const roundUnits = (value) => Math.max(0, Math.round(Number(value) || 0));

                const winnerModelForecasts = winner === 'sarima' ? sarimaForecasts : prophetForecasts;
                const otherModelForecasts = winner === 'sarima' ? prophetForecasts : sarimaForecasts;

                const labels = winnerModelForecasts.map(item => item.date);
                const winnerQty = winnerModelForecasts.map(item => roundUnits(item.predicted_qty));
                const otherQty = otherModelForecasts.map(item => roundUnits(item.predicted_qty));

                const hasBounds = winnerModelForecasts.some(item => item.upper_bound !== undefined);
                const upperBound = hasBounds
                    ? winnerModelForecasts.map(item => roundUnits(item.upper_bound))
                    : [];
                const lowerBound = hasBounds
                    ? winnerModelForecasts.map(item => roundUnits(item.lower_bound))
                    : [];

                const tomorrowPoint = winnerModelForecasts[0];
                const tomorrowValue = roundUnits(tomorrowPoint?.predicted_qty);
                const tomorrowUpper = hasBounds ? roundUnits(tomorrowPoint?.upper_bound) : null;
                const tomorrowLower = hasBounds ? roundUnits(tomorrowPoint?.lower_bound) : null;

                document.getElementById('tomorrow-forecast').textContent = `${tomorrowValue} units`;
                document.getElementById('tomorrow-range').textContent = hasBounds
                    ? `Range: ${tomorrowLower} to ${tomorrowUpper} units`
                    : 'Range: not available for this model';
                document.getElementById('tomorrow-model').textContent = `Model: ${winner.toUpperCase()}`;

                const forecastTable = document.getElementById('forecast-table');
                const tableRows = winnerModelForecasts.slice(0, 7).map((item) => {
                    const expected = roundUnits(item.predicted_qty);
                    const range = hasBounds
                        ? `${roundUnits(item.lower_bound)} to ${roundUnits(item.upper_bound)}`
                        : 'N/A';

                    return `
                        <tr class="border-b border-gray-100">
                            <td class="py-2 px-3 text-gray-700">${item.date}</td>
                            <td class="py-2 px-3 text-gray-900 font-medium">${expected}</td>
                            <td class="py-2 px-3 text-gray-600">${range}</td>
                        </tr>
                    `;
                }).join('');

                forecastTable.innerHTML = tableRows || '<tr><td colspan="3" class="py-4 text-center text-gray-500">No forecast data.</td></tr>';

                if (forecastChart) {
                    forecastChart.destroy();
                }

                const ctx = document.getElementById('forecastChart').getContext('2d');
                const datasets = [
                    {
                        label: `${winner.toUpperCase()} Forecast`,
                        data: winnerQty,
                        borderColor: 'rgb(34, 197, 94)',
                        backgroundColor: 'rgba(34, 197, 94, 0.1)',
                        tension: 0.3,
                        fill: false,
                    },
                    {
                        label: `${winner === 'sarima' ? 'Prophet' : 'SARIMA'} Forecast`,
                        data: otherQty,
                        borderColor: 'rgb(148, 163, 184)',
                        backgroundColor: 'rgba(148, 163, 184, 0.1)',
                        tension: 0.3,
                        borderDash: [6, 4],
                        fill: false,
                    }
                ];

                if (hasBounds) {
                    datasets.push(
                        {
                            label: `${winner.toUpperCase()} Upper Bound`,
                            data: upperBound,
                            borderColor: 'rgba(34, 197, 94, 0.4)',
                            borderDash: [5, 5],
                            fill: false,
                            pointRadius: 0,
                        },
                        {
                            label: `${winner.toUpperCase()} Lower Bound`,
                            data: lowerBound,
                            borderColor: 'rgba(34, 197, 94, 0.4)',
                            borderDash: [5, 5],
                            fill: false,
                            pointRadius: 0,
                        }
                    );
                }

                forecastChart = new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels: labels,
                        datasets: datasets
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: {
                                display: true,
                                labels: {
                                    usePointStyle: true,
                                    padding: 12,
                                }
                            }
                        },
                        scales: {
                            y: {
                                beginAtZero: true,
                                title: {
                                    display: true,
                                    text: 'Units'
                                }
                            },
                            x: {
                                title: {
                                    display: true,
                                    text: 'Date'
                                }
                            }
                        }
                    }
                });

                resultsEl.classList.remove('hidden');
            } catch (error) {
                setError(error.message || 'Forecast failed.');
            } finally {
                setLoading(false);
            }
        }

        document.getElementById('run-forecast').addEventListener('click', runForecast);

        document.querySelectorAll('.product-item, .top-product-item').forEach((button) => {
            button.addEventListener('click', () => {
                selectProduct(button.dataset.productId, button.dataset.productLabel);
            });
        });

        const productSearch = document.getElementById('product-search');
        productSearch.addEventListener('input', () => {
            const query = productSearch.value.trim().toLowerCase();
            document.querySelectorAll('.product-item').forEach((button) => {
                const label = (button.dataset.productLabel || '').toLowerCase();
                button.classList.toggle('hidden', query && !label.includes(query));
            });
        });
    </script>
</x-layouts.app>

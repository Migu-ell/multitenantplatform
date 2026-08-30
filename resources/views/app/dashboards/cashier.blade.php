<x-layouts.app title="Cashier dashboard">
    @php
        $chartValues = collect($salesChartData ?? [])->values();
        $dailySales = collect($salesChartDays ?? [])
            ->values()
            ->map(function ($day, $index) use ($chartValues) {
                return [
                    'day' => $day,
                    'total' => (float) $chartValues->get($index, 0),
                ];
            });
        $selectedMonthTotal = $dailySales->sum('total');
        $selectedMonthSalesDays = $dailySales->where('total', '>', 0)->count();
        $hasSelectedMonthSales = $selectedMonthTotal > 0;
    @endphp

    <div class="page-shell">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="page-heading">Cashier dashboard</h1>
                <p class="page-subheading">
                    Start checkout and review the sales recorded under your account.
                </p>
            </div>

            <x-button
                href="{{ route('app.sales.create') }}"
                variant="primary"
                class="w-full sm:w-auto"
            >
                <x-lucide name="receipt" class="h-5 w-5" />
                Start new sale
            </x-button>
        </header>

        <section class="surface-panel overflow-hidden" aria-labelledby="cashier-sales-summary">
            <h2 id="cashier-sales-summary" class="sr-only">Your sales summary</h2>

            <div class="grid lg:grid-cols-[minmax(0,1.35fr)_minmax(20rem,0.65fr)]">
                <div class="border-b border-divider p-5 sm:p-6 lg:border-b-0 lg:border-r">
                    <p class="text-app-label text-ink-muted">{{ $todaySalesLabel ?? "Today's sales" }}</p>
                    <p class="data-value mt-2 text-3xl font-bold tracking-tight text-ink sm:text-4xl">
                        ₱{{ number_format($todaySales ?? 0, 2) }}
                    </p>
                    <p class="mt-2 max-w-copy text-app-body-sm text-ink-muted">
                        Sales recorded under your cashier account for the period shown above.
                    </p>
                </div>

                <dl class="grid divide-y divide-divider bg-surface-subtle sm:grid-cols-2 sm:divide-x sm:divide-y-0">
                    <div class="p-5 sm:p-6">
                        <dt class="text-app-body-sm text-ink-muted">Lifetime sales</dt>
                        <dd class="data-value mt-2 text-app-headline text-ink">
                            ₱{{ number_format($cashierTotalSales ?? 0, 2) }}
                        </dd>
                    </div>
                    <div class="p-5 sm:p-6">
                        <dt class="text-app-body-sm text-ink-muted">Transactions</dt>
                        <dd class="data-value mt-2 text-app-headline text-ink">
                            {{ number_format($cashierTransactionCount ?? 0) }}
                        </dd>
                    </div>
                </dl>
            </div>
        </section>

        <section class="space-y-3" aria-labelledby="recent-cashier-sales">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h2 id="recent-cashier-sales" class="section-heading">Recent transactions</h2>
                    <p class="section-description">Your latest completed sales, newest first.</p>
                </div>

                <a href="{{ route('app.sales.index') }}" class="action-link w-full sm:w-auto">
                    View sales history
                    <x-lucide name="arrow-right" class="h-4 w-4" />
                </a>
            </div>

            @if ($recentTransactions->isNotEmpty())
                <div class="space-y-3 md:hidden">
                    @foreach ($recentTransactions as $sale)
                        <article class="rounded-surface border border-divider bg-surface p-4">
                            <div class="flex items-start justify-between gap-4">
                                <div class="min-w-0">
                                    <h3 class="break-words text-app-label text-ink">
                                        {{ $sale->customer?->name ?? 'Walk-in customer' }}
                                    </h3>
                                    <p class="mt-1 text-app-body-sm text-ink-muted">Sale #{{ $sale->id }}</p>
                                </div>
                                <p class="data-value shrink-0 text-app-title text-ink">
                                    ₱{{ number_format($sale->total_amount, 2) }}
                                </p>
                            </div>

                            <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-3 text-app-body-sm">
                                <div>
                                    <dt class="text-ink-muted">Items</dt>
                                    <dd class="mt-0.5 font-medium text-ink">
                                        {{ number_format($sale->items->sum('quantity')) }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-ink-muted">Payment</dt>
                                    <dd class="mt-0.5 font-medium text-ink">
                                        {{ ucfirst($sale->payment_method ?? 'cash') }}
                                    </dd>
                                </div>
                                <div class="col-span-2">
                                    <dt class="text-ink-muted">Recorded</dt>
                                    <dd class="mt-0.5 font-medium text-ink">
                                        <time datetime="{{ $sale->created_at->toIso8601String() }}">
                                            {{ $sale->created_at->format('M d, Y · h:i A') }}
                                        </time>
                                    </dd>
                                </div>
                            </dl>
                        </article>
                    @endforeach
                </div>

                <div class="hidden overflow-hidden rounded-surface border border-divider bg-surface md:block">
                    <table class="table-soft table-fixed">
                        <caption class="sr-only">
                            Your recent sales with customer, item quantity, amount, payment method, and date
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col" class="w-[11%]">Sale</th>
                                <th scope="col" class="w-[25%]">Customer</th>
                                <th scope="col" class="w-[11%]">Items</th>
                                <th scope="col" class="w-[18%] text-right">Total</th>
                                <th scope="col" class="w-[15%]">Payment</th>
                                <th scope="col" class="w-[20%]">Recorded</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($recentTransactions as $sale)
                                <tr>
                                    <td class="font-medium">#{{ $sale->id }}</td>
                                    <td class="break-words font-medium">
                                        {{ $sale->customer?->name ?? 'Walk-in customer' }}
                                    </td>
                                    <td class="tabular-data">
                                        {{ number_format($sale->items->sum('quantity')) }}
                                    </td>
                                    <td class="numeric-cell font-semibold">
                                        ₱{{ number_format($sale->total_amount, 2) }}
                                    </td>
                                    <td>{{ ucfirst($sale->payment_method ?? 'cash') }}</td>
                                    <td>
                                        <time datetime="{{ $sale->created_at->toIso8601String() }}">
                                            <span class="block">{{ $sale->created_at->format('M d, Y') }}</span>
                                            <span class="block text-ink-muted">{{ $sale->created_at->format('h:i A') }}</span>
                                        </time>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="empty-state">
                    <x-lucide name="receipt" class="mx-auto h-8 w-8 text-ink-muted" />
                    <h3 class="empty-state-title mt-3">No sales recorded yet</h3>
                    <p class="empty-state-copy">
                        Complete your first checkout to see it in your recent transactions.
                    </p>
                    <div class="mt-5">
                        <x-button href="{{ route('app.sales.create') }}" variant="primary">
                            Start new sale
                        </x-button>
                    </div>
                </div>
            @endif
        </section>

        <section class="surface-panel p-4 sm:p-5" aria-labelledby="monthly-sales-heading">
            <div class="flex flex-col gap-4 border-b border-divider pb-4 lg:flex-row lg:items-end lg:justify-between">
                <div>
                    <h2 id="monthly-sales-heading" class="section-heading">Daily sales</h2>
                    <p class="section-description">
                        Sales recorded under your account for {{ $selectedMonthLabel }}.
                    </p>
                </div>

                <form
                    method="GET"
                    action="{{ route('app.dashboard') }}"
                    class="flex flex-col gap-2 sm:flex-row sm:items-end"
                >
                    <div class="field-group sm:min-w-52">
                        <label for="cashier-reporting-month" class="form-label">Reporting month</label>
                        <select
                            id="cashier-reporting-month"
                            name="month"
                            class="form-control w-full"
                        >
                            @foreach ($monthOptions as $option)
                                <option value="{{ $option['value'] }}" @selected($selectedMonth === $option['value'])>
                                    {{ $option['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <x-button type="submit" variant="secondary" class="w-full sm:w-auto">
                        Show month
                    </x-button>
                </form>
            </div>

            <dl class="grid border-b border-divider sm:grid-cols-2">
                <div class="py-4 sm:border-r sm:border-divider sm:pr-5">
                    <dt class="text-app-body-sm text-ink-muted">Selected-month sales</dt>
                    <dd class="data-value mt-1 text-app-title text-ink">
                        ₱{{ number_format($selectedMonthTotal, 2) }}
                    </dd>
                </div>
                <div class="border-t border-divider py-4 sm:border-t-0 sm:pl-5">
                    <dt class="text-app-body-sm text-ink-muted">Days with sales</dt>
                    <dd class="data-value mt-1 text-app-title text-ink">
                        {{ number_format($selectedMonthSalesDays) }}
                    </dd>
                </div>
            </dl>

            <div class="grid gap-5 pt-5 xl:grid-cols-[minmax(0,1.7fr)_minmax(18rem,0.7fr)]">
                <div>
                    <h3 class="text-app-label text-ink">Daily trend</h3>
                    <p id="cashier-chart-summary" class="mt-1 text-app-body-sm text-ink-muted">
                        {{ $hasSelectedMonthSales
                            ? 'The chart shows how your recorded sales changed across the selected month.'
                            : 'No sales were recorded under your account during the selected month.' }}
                    </p>

                    @if ($hasSelectedMonthSales)
                        <div id="cashier-chart-region" class="relative mt-4 h-64 sm:h-72">
                            <canvas
                                id="cashierSalesChart"
                                role="img"
                                aria-label="Line chart of your daily sales for {{ $selectedMonthLabel }}"
                                aria-describedby="cashier-chart-summary"
                            >
                                Daily sales for {{ $selectedMonthLabel }} are listed in the adjacent table.
                            </canvas>
                        </div>
                        <p id="cashier-chart-state" class="alert alert-info mt-4" hidden>
                            The visual chart could not load. Exact daily values remain available in the table.
                        </p>
                    @else
                        <div class="empty-state mt-4 flex h-64 flex-col items-center justify-center">
                            <x-lucide name="bar-chart-3" class="h-8 w-8 text-ink-muted" />
                            <h3 class="empty-state-title mt-3">No sales for this month</h3>
                            <p class="empty-state-copy">
                                Choose another month or complete a sale to begin the daily trend.
                            </p>
                        </div>
                    @endif
                </div>

                <div>
                    <h3 id="cashier-daily-totals-heading" class="text-app-label text-ink">Daily totals</h3>
                    <p class="mt-1 text-app-body-sm text-ink-muted">
                        {{ $hasSelectedMonthSales
                            ? 'Exact values represented by the chart.'
                            : 'Daily values for the selected month.' }}
                    </p>

                    <div
                        class="table-region mt-4 max-h-72 overflow-y-auto"
                        role="region"
                        aria-labelledby="cashier-daily-totals-heading"
                        tabindex="0"
                    >
                        <table class="table-soft">
                            <caption class="sr-only">Daily sales totals for {{ $selectedMonthLabel }}</caption>
                            <thead class="sticky top-0">
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col" class="text-right">Sales</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($dailySales as $day)
                                    <tr>
                                        <td>{{ $day['day'] }}</td>
                                        <td class="numeric-cell font-medium">
                                            ₱{{ number_format($day['total'], 2) }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    </div>

    @if ($hasSelectedMonthSales)
        <script>
            document.addEventListener('DOMContentLoaded', async function () {
                const canvas = document.getElementById('cashierSalesChart');
                const chartRegion = document.getElementById('cashier-chart-region');
                const chartState = document.getElementById('cashier-chart-state');

                if (!canvas || !chartRegion || !chartState) {
                    return;
                }

                const showFallback = () => {
                    chartRegion.hidden = true;
                    chartState.hidden = false;
                };
                const styles = window.getComputedStyle(document.documentElement);
                const color = (token, opacity = null) => {
                    const channels = styles.getPropertyValue(`--magjp-color-${token}`).trim();

                    return opacity === null
                        ? `rgb(${channels})`
                        : `rgb(${channels} / ${opacity})`;
                };
                const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                const currency = new Intl.NumberFormat('en-PH', {
                    style: 'currency',
                    currency: 'PHP',
                    minimumFractionDigits: 2,
                });

                try {
                    const ChartConstructor = await window.MAGJP?.loadChart?.();

                    if (typeof ChartConstructor !== 'function') {
                        throw new Error('Chart module unavailable.');
                    }

                    new ChartConstructor(canvas, {
                        type: 'line',
                        data: {
                            labels: @json($dailySales->pluck('day')->values()),
                            datasets: [{
                                label: 'Sales',
                                data: @json($dailySales->pluck('total')->values()),
                                borderColor: color('primary'),
                                backgroundColor: color('primary', 0.08),
                                borderWidth: 2,
                                fill: true,
                                tension: 0.2,
                                pointBackgroundColor: color('surface'),
                                pointBorderColor: color('primary'),
                                pointBorderWidth: 2,
                                pointRadius: 2,
                                pointHoverRadius: 4,
                            }],
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: reduceMotion ? false : { duration: 175 },
                            interaction: {
                                intersect: false,
                                mode: 'index',
                            },
                            plugins: {
                                legend: { display: false },
                                tooltip: {
                                    callbacks: {
                                        label: function (context) {
                                            return currency.format(context.parsed.y);
                                        },
                                    },
                                },
                            },
                            scales: {
                                x: {
                                    grid: { display: false },
                                    ticks: {
                                        color: color('ink-muted'),
                                        maxRotation: 0,
                                        autoSkip: true,
                                        maxTicksLimit: 8,
                                    },
                                },
                                y: {
                                    beginAtZero: true,
                                    grid: { color: color('divider', 0.8) },
                                    ticks: {
                                        color: color('ink-muted'),
                                        callback: function (value) {
                                            return '₱' + Number(value).toLocaleString('en-PH');
                                        },
                                    },
                                },
                            },
                        },
                    });
                } catch (error) {
                    showFallback();
                }
            }, { once: true });
        </script>
    @endif
</x-layouts.app>

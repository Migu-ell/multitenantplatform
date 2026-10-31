<x-layouts.app>
    <div class="max-w-7xl mx-auto space-y-8">
        <x-page-summary-hero page="dashboard" eyebrow="Cashier Dashboard" title="Cashier Dashboard"
                             description="Record sales and review your totals." :stats="$pageSummary" :month="$selectedMonth">
            <x-slot:actions>
                <x-summary-month-filter :options="$monthOptions" :selected="$selectedMonth" />
            </x-slot:actions>
        </x-page-summary-hero>

        <section class="grid gap-6 xl:grid-cols-[1.35fr_0.65fr]">
            <div class="workspace-panel p-5">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between pb-4 border-b border-slate-200">
                    <div>
                        <h2 class="workspace-panel-title">Daily Sales</h2>
                        <p class="workspace-mobile-redundant workspace-panel-description">Your daily sales for {{ $selectedMonthLabel }}.</p>
                    </div>
                    <span class="rounded-lg bg-teal-50 px-3 py-2 text-sm font-semibold text-teal-700">{{ $selectedMonthLabel }}</span>
                </div>
                <div class="mt-6 h-80">
                    <canvas id="cashierSalesChart" role="img" aria-label="Your daily sales revenue in Philippine pesos for {{ $selectedMonthLabel }}"></canvas>
                </div>
            </div>

            <div class="space-y-4">
                <div class="metric-card h-auto">
                    <p class="metric-card-label">Lifetime revenue</p>
                    <p class="metric-card-value">&#8369;{{ number_format($cashierTotalSales ?? 0, 2) }}</p>
                    <p class="workspace-mobile-redundant mt-2 text-sm text-slate-600">All sales you have recorded.</p>
                </div>

                <div class="rounded-2xl app-hero-surface p-6 text-white shadow-sm ring-1 ring-white/10">
                    <h2 class="text-lg font-semibold">Sales actions</h2>
                    <div class="mt-5 grid gap-3">
                        <x-button href="{{ route('app.sales.create') }}" variant="primary" class="w-full">
                            <i class="fas fa-plus-circle"></i>
                            Start New Sale
                        </x-button>
                        <a href="{{ route('app.sales.index') }}" class="inline-flex w-full items-center justify-center gap-2 rounded-xl border border-white/10 bg-white/[0.06] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-white/[0.1] focus:outline-none focus:ring-4 focus:ring-cyan-400/10">
                            <i class="fas fa-receipt"></i>
                            Review My Sales
                        </a>
                    </div>
                </div>
            </div>
        </section>

        <section class="workspace-panel p-5">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between pb-4 border-b border-slate-200">
                <div>
                    <h2 class="workspace-panel-title">Recent Transactions</h2>
                    <p class="workspace-mobile-redundant workspace-panel-description">Your latest recorded sales.</p>
                </div>
                <a href="{{ route('app.sales.index') }}" class="text-sm font-semibold text-teal-700 hover:text-teal-900">View all</a>
            </div>

            <div class="mt-6 overflow-x-auto">
                <table class="min-w-full text-left text-sm text-slate-600">
                    <thead class="bg-slate-50 text-slate-900">
                        <tr>
                            <th class="px-4 py-3 font-semibold">ID</th>
                            <th class="px-4 py-3 font-semibold">Customer</th>
                            <th class="px-4 py-3 font-semibold">Amount</th>
                            <th class="px-4 py-3 font-semibold">Items</th>
                            <th class="px-4 py-3 font-semibold">Payment</th>
                            <th class="px-4 py-3 font-semibold">Sold</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        @forelse ($recentTransactions as $sale)
                            <tr class="hover:bg-slate-50">
                                <td class="px-4 py-4 font-mono text-xs text-slate-900">{{ $sale->id }}</td>
                                <td class="px-4 py-4">{{ $sale->customer?->name ?? 'Walk-in' }}</td>
                                <td class="px-4 py-4 font-semibold text-slate-900">&#8369;{{ number_format($sale->total_amount, 2) }}</td>
                                <td class="px-4 py-4">{{ $sale->items->sum('quantity') > 0 ? $sale->items->sum('quantity').' items' : 'Not recorded' }}</td>
                                <td class="px-4 py-4">{{ $sale->payment_method ? ucfirst($sale->payment_method) : 'Not recorded' }}</td>
                                <td class="px-4 py-4">{{ $sale->saleTime()?->setTimezone(\App\Actions\Dashboard\BuildShopAdminDashboardSnapshot::TIME_ZONE)->format('M d, Y') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-8 text-center text-slate-500">You have not recorded any sales yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const ctx = document.getElementById('cashierSalesChart')?.getContext('2d');
            if (!ctx) {
                return;
            }

            new Chart(ctx, {
                type: 'line',
                data: {
                    labels: @json($salesChartDays ?? []),
                    datasets: [{
                        label: 'Sales',
                        data: @json($salesChartData ?? []),
                        borderColor: '#06B6D4',
                        backgroundColor: 'rgba(6, 182, 212, 0.18)',
                        borderWidth: 3,
                        fill: true,
                        tension: 0.35,
                        pointBackgroundColor: '#FFFFFF',
                        pointBorderColor: '#06B6D4',
                        pointBorderWidth: 2,
                        pointRadius: 4,
                        pointHoverRadius: 6,
                    }],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: {
                        x: { grid: { display: false }, ticks: { color: '#475569' } },
                        y: {
                            beginAtZero: true,
                            grid: { color: 'rgba(148, 163, 184, 0.15)' },
                            ticks: {
                                color: '#475569',
                                callback: function (value) {
                                    return 'PHP ' + value.toLocaleString();
                                }
                            }
                        }
                    }
                }
            });
        });
    </script>
</x-layouts.app>

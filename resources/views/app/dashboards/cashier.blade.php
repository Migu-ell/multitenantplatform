<x-layouts.app>
    <div class="max-w-7xl mx-auto space-y-8">
        <section class="rounded-2xl app-hero-surface px-6 py-8 shadow-sm ring-1 ring-white/10 text-white">
            <div class="grid gap-6 lg:grid-cols-[1.45fr_1fr] lg:items-end">
                <div class="space-y-4">
                    <p class="text-xs uppercase tracking-[0.18em] text-cyan-300">Cashier Dashboard</p>
                    <h1 class="text-3xl font-semibold tracking-tight">Cashier Workspace</h1>
                    <p class="max-w-2xl text-slate-200/90 text-sm sm:text-base">Start sales quickly, keep your totals visible, and stay focused on checkout work.</p>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="rounded-2xl bg-white/[0.06] p-5 shadow-sm ring-1 ring-white/10 backdrop-blur">
                        <p class="text-sm uppercase tracking-[0.14em] text-cyan-300">{{ $todaySalesLabel }}</p>
                        <p class="mt-3 text-3xl font-semibold">&#8369;{{ number_format($todaySales ?? 0, 2) }}</p>
                        <p class="mt-2 text-sm text-slate-300">Your recorded sales for this period</p>
                    </div>
                    <div class="rounded-2xl bg-white/[0.06] p-5 shadow-sm ring-1 ring-white/10 backdrop-blur">
                        <p class="text-sm uppercase tracking-[0.14em] text-cyan-300">Transactions</p>
                        <p class="mt-3 text-3xl font-semibold">{{ $cashierTransactionCount ?? 0 }}</p>
                        <p class="mt-2 text-sm text-slate-300">All transactions handled by you</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="grid gap-6 xl:grid-cols-[1.35fr_0.65fr]">
            <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between pb-4 border-b border-slate-200">
                    <div>
                        <h2 class="text-lg font-semibold text-slate-900">Sales Overview</h2>
                        <p class="mt-1 text-sm text-slate-500">Your daily sales for {{ $selectedMonthLabel }}.</p>
                    </div>
                    <form method="GET" action="{{ route('app.dashboard') }}">
                        <select name="month" onchange="this.form.submit()" class="rounded-2xl border-slate-200 text-sm font-semibold text-slate-700 shadow-sm focus:border-cyan-500 focus:ring-cyan-500">
                            @foreach ($monthOptions as $option)
                                <option value="{{ $option['value'] }}" @selected($selectedMonth === $option['value'])>{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                    </form>
                </div>
                <div class="mt-6 h-80">
                    <canvas id="cashierSalesChart"></canvas>
                </div>
            </div>

            <div class="space-y-6">
                <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
                    <p class="text-sm font-semibold uppercase tracking-[0.14em] text-slate-500">Total Sales</p>
                    <p class="mt-4 text-4xl font-semibold text-slate-900">&#8369;{{ number_format($cashierTotalSales ?? 0, 2) }}</p>
                    <p class="mt-2 text-sm text-slate-500">Lifetime sales recorded under your cashier account.</p>
                </div>

                <div class="rounded-2xl app-hero-surface p-6 text-white shadow-sm ring-1 ring-white/10">
                    <h2 class="text-lg font-semibold">Next best action</h2>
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

        <section class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between pb-4 border-b border-slate-200">
                <div>
                    <h2 class="text-lg font-semibold text-slate-900">Recent Transactions</h2>
                    <p class="mt-1 text-sm text-slate-500">Latest sales handled by your cashier account.</p>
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
                                <td class="px-4 py-4">{{ $sale->items->sum('quantity') }} items</td>
                                <td class="px-4 py-4">{{ ucfirst($sale->payment_method ?? 'cash') }}</td>
                                <td class="px-4 py-4">{{ $sale->saleTime()?->setTimezone(\App\Actions\Dashboard\BuildShopAdminDashboardSnapshot::TIME_ZONE)->format('M d, Y') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-8 text-center text-slate-500">No cashier transactions available yet.</td>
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

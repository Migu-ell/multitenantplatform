<x-layouts.app title="Shop dashboard">
    @php
        $snapshot = $dashboardSnapshot;
        $displaySales = (string) $snapshot['data']['sales_today']['amount'];
        $displayTransactionCount = (int) $snapshot['data']['sales_today']['transaction_count'];
        $displaySalesLabel = (string) ($todaySalesLabel ?? "Today's sales");
        $productCount = (int) ($totalProducts ?? 0);
        $customerCount = (int) ($totalCustomers ?? 0);
        $lowStockTotal = (int) $snapshot['data']['queues']['low_stock_product_count'];
        $ongoingRepairsTotal = (int) $snapshot['data']['queues']['ongoing_repair_count'];
        $transactions = collect($snapshot['data']['recent_sales']);
        $repairJobs = collect($snapshot['data']['recent_repairs']);
        $chartLabels = array_values($salesChartDays ?? []);
        $chartValues = array_map('floatval', array_values($salesChartData ?? []));
        $monthlyRevenue = array_sum($chartValues);
        $daysWithSales = count(array_filter($chartValues, fn ($value) => $value > 0));
        $chartHasData = $daysWithSales > 0;
        $monthChoices = $monthOptions ?? [];
        $activeMonth = (string) ($selectedMonth ?? now()->format('Y-m'));
        $activeMonthLabel = (string) ($selectedMonthLabel ?? now()->format('F Y'));
        $snapshotTime = \Illuminate\Support\Carbon::parse($snapshot['meta']['snapshot_at'])
            ->setTimezone($snapshot['meta']['time_zone']);
        $repairStatusLabels = [
            'pending' => 'Pending',
            'in_progress' => 'In progress',
            'completed' => 'Completed',
            'released' => 'Released',
        ];
    @endphp

    <div
        class="page-shell"
        x-data="shopDashboardPoller({
            endpoint: @js(route('app.dashboard.snapshot')),
            initialSnapshot: @js($snapshot),
        })"
    >
        <header class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0">
                <h1 class="page-heading">Shop overview</h1>
                <p class="page-subheading">
                    Sales, stock, and repair work that may need your attention.
                </p>
                <p class="mt-2 flex flex-wrap items-center gap-x-2 text-app-body-sm text-ink-muted">
                    <span x-text="statusText">Auto-refresh on · Updated just now</span>
                    <span x-show="isFetching" x-cloak>Updating…</span>
                    <time
                        datetime="{{ $snapshotTime->toIso8601String() }}"
                        x-bind:datetime="snapshot.meta.snapshot_at"
                        x-text="`Snapshot ${formatRecordedAt(snapshot.meta.snapshot_at)}`"
                    >
                        Snapshot {{ $snapshotTime->format('M j, g:i A') }}
                    </time>
                </p>
                <p class="sr-only" aria-live="polite" x-text="announcement"></p>
            </div>

            <div class="flex w-full flex-col gap-2 sm:w-auto sm:flex-row">
                <x-button
                    type="button"
                    variant="secondary"
                    class="w-full sm:w-auto"
                    aria-label="Refresh dashboard data"
                    x-on:click="manualRefresh"
                    x-bind:disabled="isFetching || stopped"
                    x-bind:aria-busy="isFetching"
                >
                    <x-lucide name="gauge" class="h-5 w-5" />
                    <span x-text="stopped ? 'Session ended' : (isFetching ? 'Updating…' : (failureCount > 0 ? 'Retry update' : 'Refresh data'))">
                        Refresh data
                    </span>
                </x-button>
                <x-button href="{{ route('app.sales.create') }}" class="w-full sm:w-auto">
                    <x-lucide name="receipt" class="h-5 w-5" />
                    Record sale
                </x-button>
            </div>
        </header>

        <section aria-labelledby="operations-heading" class="surface-panel overflow-hidden">
            <div class="border-b border-divider px-4 py-4 sm:px-5">
                <h2 id="operations-heading" class="section-heading">Current operations</h2>
                <p class="section-description">Revenue and work queues from this page snapshot.</p>
            </div>

            <div class="grid min-w-0 lg:grid-cols-[minmax(0,1.2fr)_minmax(20rem,0.8fr)]">
                <div class="min-w-0 p-5 sm:p-6 lg:border-r lg:border-divider">
                    <div class="flex items-start gap-3">
                        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-control bg-success-soft text-success" aria-hidden="true">
                            <x-lucide name="trending-up" class="h-5 w-5" />
                        </span>
                        <div class="min-w-0">
                            <p class="text-app-body-sm text-ink-muted">{{ $displaySalesLabel }}</p>
                            <p class="data-value mt-1 break-words text-app-display text-ink">
                                <span x-text="formatMoney(snapshot.data.sales_today.amount)">
                                    ₱{{ number_format((float) $displaySales, 2) }}
                                </span>
                            </p>
                            <p class="mt-2 text-app-body-sm text-ink-muted">
                                <span class="data-value font-semibold text-ink" x-text="snapshot.data.sales_today.transaction_count">
                                    {{ $displayTransactionCount }}
                                </span>
                                <span x-text="Number(snapshot.data.sales_today.transaction_count) === 1 ? 'transaction recorded today.' : 'transactions recorded today.'">
                                    {{ $displayTransactionCount === 1 ? 'transaction recorded today.' : 'transactions recorded today.' }}
                                </span>
                            </p>
                        </div>
                    </div>
                </div>

                <ul class="divide-y divide-divider border-t border-divider lg:border-t-0">
                    <li class="flex min-h-24 items-center gap-3 px-4 py-4 sm:px-5">
                        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-control bg-warning-soft text-warning" aria-hidden="true">
                            <x-lucide name="package" class="h-5 w-5" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="text-app-label text-ink">Low stock</p>
                            <p class="mt-1 text-app-body-sm text-ink-muted">
                                <span class="data-value font-semibold text-ink" x-text="snapshot.data.queues.low_stock_product_count">{{ $lowStockTotal }}</span>
                                <span x-text="Number(snapshot.data.queues.low_stock_product_count) === 1 ? 'product is' : 'products are'">
                                    {{ $lowStockTotal === 1 ? 'product is' : 'products are' }}
                                </span>
                                at or below the reorder level.
                            </p>
                        </div>
                        <a
                            href="{{ route('app.products.index') }}"
                            class="btn-icon shrink-0"
                            aria-label="View inventory and low-stock products"
                        >
                            <x-lucide name="arrow-right" class="h-5 w-5" />
                        </a>
                    </li>

                    <li class="flex min-h-24 items-center gap-3 px-4 py-4 sm:px-5">
                        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-control bg-info-soft text-info" aria-hidden="true">
                            <x-lucide name="wrench" class="h-5 w-5" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="text-app-label text-ink">Ongoing repairs</p>
                            <p class="mt-1 text-app-body-sm text-ink-muted">
                                <span class="data-value font-semibold text-ink" x-text="snapshot.data.queues.ongoing_repair_count">{{ $ongoingRepairsTotal }}</span>
                                <span x-text="Number(snapshot.data.queues.ongoing_repair_count) === 1 ? 'job needs' : 'jobs need'">
                                    {{ $ongoingRepairsTotal === 1 ? 'job needs' : 'jobs need' }}
                                </span>
                                progress or completion.
                            </p>
                        </div>
                        <a
                            href="{{ route('app.repair-jobs.index') }}"
                            class="btn-icon shrink-0"
                            aria-label="View ongoing repair jobs"
                        >
                            <x-lucide name="arrow-right" class="h-5 w-5" />
                        </a>
                    </li>
                </ul>
            </div>
        </section>

        <div class="grid min-w-0 gap-6 xl:grid-cols-[minmax(0,1.35fr)_minmax(20rem,0.85fr)]">
            <section aria-labelledby="recent-sales-heading" class="surface-panel min-w-0 overflow-hidden">
                <div class="flex flex-col gap-3 border-b border-divider px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                    <div>
                        <h2 id="recent-sales-heading" class="section-heading">Recent sales</h2>
                        <p class="section-description">Latest recorded transactions across the shop.</p>
                    </div>
                    <a href="{{ route('app.sales.index') }}" class="action-link w-full shrink-0 sm:w-auto">
                        Sales history
                        <x-lucide name="arrow-right" class="h-4 w-4" />
                    </a>
                </div>

                <div x-show="!ready">
                @if ($transactions->isEmpty())
                    <div class="p-4 sm:p-5">
                        <div class="empty-state">
                            <p class="empty-state-title">No sales recorded yet</p>
                            <p class="empty-state-copy">New transactions will appear here after checkout.</p>
                        </div>
                    </div>
                @else
                    <ul role="list" class="divide-y divide-divider md:hidden">
                        @foreach ($transactions as $sale)
                            @php
                                $itemCount = (int) $sale['item_count'];
                                $paymentLabel = ucwords(str_replace('_', ' ', (string) $sale['payment_method']));
                                $recordedAt = \Illuminate\Support\Carbon::parse($sale['recorded_at']);
                            @endphp
                            <li class="px-4 py-4">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="truncate text-app-label text-ink">
                                            {{ $sale['customer_name'] }}
                                        </p>
                                        <p class="mt-1 text-app-body-sm text-ink-muted">
                                            Sale #{{ $sale['id'] }} · {{ $itemCount }} {{ $itemCount === 1 ? 'item' : 'items' }}
                                        </p>
                                    </div>
                                    <p class="data-value shrink-0 text-app-label text-ink">
                                        ₱{{ number_format((float) $sale['amount'], 2) }}
                                    </p>
                                </div>
                                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-app-body-sm text-ink-muted">
                                    <span>{{ $paymentLabel }}</span>
                                    <time datetime="{{ $recordedAt->toIso8601String() }}">
                                        {{ $recordedAt->format('M j, Y · g:i A') }}
                                    </time>
                                </div>
                            </li>
                        @endforeach
                    </ul>

                    <div
                        class="hidden max-w-full overflow-x-auto md:block"
                        role="region"
                        aria-label="Recent sales table"
                        tabindex="0"
                    >
                        <table class="table-soft min-w-[44rem]">
                            <caption class="sr-only">Latest recorded shop sales</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Sale</th>
                                    <th scope="col">Customer</th>
                                    <th scope="col" data-numeric>Amount</th>
                                    <th scope="col" data-numeric>Items</th>
                                    <th scope="col">Payment</th>
                                    <th scope="col">Recorded</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($transactions as $sale)
                                    @php
                                        $itemCount = (int) $sale['item_count'];
                                        $paymentLabel = ucwords(str_replace('_', ' ', (string) $sale['payment_method']));
                                        $recordedAt = \Illuminate\Support\Carbon::parse($sale['recorded_at']);
                                    @endphp
                                    <tr>
                                        <td class="font-medium">#{{ $sale['id'] }}</td>
                                        <td>{{ $sale['customer_name'] }}</td>
                                        <td data-numeric class="font-semibold">₱{{ number_format((float) $sale['amount'], 2) }}</td>
                                        <td data-numeric>{{ $itemCount }}</td>
                                        <td>{{ $paymentLabel }}</td>
                                        <td>
                                            <time datetime="{{ $recordedAt->toIso8601String() }}">
                                                {{ $recordedAt->format('M j, Y') }}
                                            </time>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                </div>

                <div x-show="ready" x-cloak>
                    <div x-show="recentSales.length === 0" class="p-4 sm:p-5">
                        <div class="empty-state">
                            <p class="empty-state-title">No sales recorded yet</p>
                            <p class="empty-state-copy">New transactions will appear here after checkout.</p>
                        </div>
                    </div>

                    <ul x-show="recentSales.length > 0" role="list" class="divide-y divide-divider md:hidden">
                        <template x-for="sale in recentSales" :key="sale.id">
                            <li class="px-4 py-4">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="truncate text-app-label text-ink" x-text="sale.customer_name"></p>
                                        <p class="mt-1 text-app-body-sm text-ink-muted">
                                            Sale #<span x-text="sale.id"></span>
                                            <span aria-hidden="true">·</span>
                                            <span x-text="sale.item_count"></span>
                                            <span x-text="Number(sale.item_count) === 1 ? 'item' : 'items'"></span>
                                        </p>
                                    </div>
                                    <p class="data-value shrink-0 text-app-label text-ink" x-text="formatMoney(sale.amount)"></p>
                                </div>
                                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-app-body-sm text-ink-muted">
                                    <span x-text="paymentLabel(sale.payment_method)"></span>
                                    <time
                                        x-bind:datetime="sale.recorded_at"
                                        x-text="formatRecordedAt(sale.recorded_at)"
                                    ></time>
                                </div>
                            </li>
                        </template>
                    </ul>

                    <div
                        x-show="recentSales.length > 0"
                        class="hidden max-w-full overflow-x-auto md:block"
                        role="region"
                        aria-label="Recent sales table"
                        tabindex="0"
                    >
                        <table class="table-soft min-w-[44rem]">
                            <caption class="sr-only">Latest recorded shop sales</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Sale</th>
                                    <th scope="col">Customer</th>
                                    <th scope="col" data-numeric>Amount</th>
                                    <th scope="col" data-numeric>Items</th>
                                    <th scope="col">Payment</th>
                                    <th scope="col">Recorded</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="sale in recentSales" :key="sale.id">
                                    <tr>
                                        <td class="font-medium">#<span x-text="sale.id"></span></td>
                                        <td x-text="sale.customer_name"></td>
                                        <td data-numeric class="font-semibold" x-text="formatMoney(sale.amount)"></td>
                                        <td data-numeric x-text="sale.item_count"></td>
                                        <td x-text="paymentLabel(sale.payment_method)"></td>
                                        <td>
                                            <time
                                                x-bind:datetime="sale.recorded_at"
                                                x-text="formatRecordedAt(sale.recorded_at)"
                                            ></time>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <section aria-labelledby="recent-repairs-heading" class="surface-panel min-w-0 overflow-hidden">
                <div class="flex flex-col gap-3 border-b border-divider px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                    <div>
                        <h2 id="recent-repairs-heading" class="section-heading">Recent repairs</h2>
                        <p class="section-description">Latest jobs and their recorded status.</p>
                    </div>
                    <a href="{{ route('app.repair-jobs.index') }}" class="action-link w-full shrink-0 sm:w-auto">
                        Repair queue
                        <x-lucide name="arrow-right" class="h-4 w-4" />
                    </a>
                </div>

                <div x-show="!ready">
                    @if ($repairJobs->isEmpty())
                        <div class="p-4 sm:p-5">
                            <div class="empty-state">
                                <p class="empty-state-title">No repair jobs recorded</p>
                                <p class="empty-state-copy">Create a repair job when a customer leaves a device for service.</p>
                            </div>
                        </div>
                    @else
                        <ul role="list" class="divide-y divide-divider">
                            @foreach ($repairJobs as $job)
                                @php
                                    $status = (string) $job['status'];
                                    $statusLabel = $repairStatusLabels[$status];
                                    $updatedAt = \Illuminate\Support\Carbon::parse($job['updated_at']);
                                @endphp
                                <li class="px-4 py-4 sm:px-5">
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="min-w-0">
                                            <p class="truncate text-app-label text-ink">{{ $job['device'] }}</p>
                                            <p class="mt-1 truncate text-app-body-sm text-ink-muted">
                                                Job #{{ $job['id'] }} · {{ $job['customer_name'] }}
                                            </p>
                                        </div>
                                        <x-badge :status="$status" class="shrink-0">{{ $statusLabel }}</x-badge>
                                    </div>
                                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-app-body-sm text-ink-muted">
                                        <span>{{ $job['technician_name'] }}</span>
                                        <time datetime="{{ $updatedAt->toIso8601String() }}">
                                            {{ $updatedAt->format('M j, Y · g:i A') }}
                                        </time>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>

                <div x-show="ready" x-cloak>
                    <div x-show="recentRepairs.length === 0" class="p-4 sm:p-5">
                        <div class="empty-state">
                            <p class="empty-state-title">No repair jobs recorded</p>
                            <p class="empty-state-copy">Create a repair job when a customer leaves a device for service.</p>
                        </div>
                    </div>

                    <ul x-show="recentRepairs.length > 0" role="list" class="divide-y divide-divider">
                        <template x-for="repair in recentRepairs" :key="repair.id">
                            <li class="px-4 py-4 sm:px-5">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="truncate text-app-label text-ink" x-text="repair.device"></p>
                                        <p class="mt-1 truncate text-app-body-sm text-ink-muted">
                                            Job #<span x-text="repair.id"></span>
                                            <span aria-hidden="true">·</span>
                                            <span x-text="repair.customer_name"></span>
                                        </p>
                                    </div>
                                    <span
                                        class="status-badge shrink-0"
                                        x-bind:class="repairStatusClass(repair.status)"
                                        x-text="repairStatusLabel(repair.status)"
                                    ></span>
                                </div>
                                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-app-body-sm text-ink-muted">
                                    <span x-text="repair.technician_name"></span>
                                    <time
                                        x-bind:datetime="repair.updated_at"
                                        x-text="formatRecordedAt(repair.updated_at)"
                                    ></time>
                                </div>
                            </li>
                        </template>
                    </ul>
                </div>
            </section>
        </div>

        <section aria-labelledby="records-heading" class="surface-panel overflow-hidden">
            <div class="border-b border-divider px-4 py-4 sm:px-5">
                <h2 id="records-heading" class="section-heading">Shop records</h2>
                <p class="section-description">Manage the people and products used in daily operations.</p>
            </div>

            <ul class="grid divide-y divide-divider sm:grid-cols-2 sm:divide-x sm:divide-y-0">
                <li class="flex min-w-0 items-center gap-3 p-4 sm:p-5">
                    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-control bg-info-soft text-info" aria-hidden="true">
                        <x-lucide name="users-round" class="h-5 w-5" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="text-app-label text-ink">Customers</p>
                        <p class="mt-1 text-app-body-sm text-ink-muted">
                            <span class="data-value font-semibold text-ink">{{ $customerCount }}</span>
                            {{ $customerCount === 1 ? 'customer record' : 'customer records' }}
                        </p>
                    </div>
                    <a
                        href="{{ route('app.customers.index') }}"
                        class="btn-icon shrink-0"
                        aria-label="Manage customer records"
                    >
                        <x-lucide name="arrow-right" class="h-5 w-5" />
                    </a>
                </li>

                <li class="flex min-w-0 items-center gap-3 p-4 sm:p-5">
                    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-control bg-primary-soft text-primary" aria-hidden="true">
                        <x-lucide name="package" class="h-5 w-5" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="text-app-label text-ink">Products</p>
                        <p class="mt-1 text-app-body-sm text-ink-muted">
                            <span class="data-value font-semibold text-ink">{{ $productCount }}</span>
                            {{ $productCount === 1 ? 'product record' : 'product records' }}
                        </p>
                    </div>
                    <a
                        href="{{ route('app.products.index') }}"
                        class="btn-icon shrink-0"
                        aria-label="Manage product records"
                    >
                        <x-lucide name="arrow-right" class="h-5 w-5" />
                    </a>
                </li>
            </ul>
        </section>

        <section aria-labelledby="monthly-sales-heading" class="surface-panel overflow-hidden">
            <div class="flex flex-col gap-4 border-b border-divider px-4 py-4 sm:px-5 lg:flex-row lg:items-center lg:justify-between">
                <div>
                    <h2 id="monthly-sales-heading" class="section-heading">Monthly sales</h2>
                    <p class="section-description">Daily recorded revenue for a selected month.</p>
                </div>

                <form method="GET" action="{{ route('app.dashboard') }}" class="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-end">
                    <div class="field-group min-w-0 sm:min-w-48">
                        <label for="dashboard-month" class="form-label">Month</label>
                        <select id="dashboard-month" name="month" class="form-control w-full">
                            @foreach ($monthChoices as $month)
                                <option value="{{ $month['value'] }}" @selected($activeMonth === $month['value'])>
                                    {{ $month['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <x-button type="submit" variant="secondary" class="w-full sm:w-auto">
                        Apply month
                    </x-button>
                </form>
            </div>

            <div class="p-4 sm:p-5">
                <p id="sales-chart-summary" class="text-app-body-sm text-ink-muted">
                    <span class="font-semibold text-ink">₱{{ number_format($monthlyRevenue, 2) }}</span>
                    recorded across
                    <span class="font-semibold text-ink">{{ $daysWithSales }}</span>
                    {{ $daysWithSales === 1 ? 'day' : 'days' }} with sales in {{ $activeMonthLabel }}.
                </p>

                @if ($chartHasData)
                    <div id="sales-chart-region" class="mt-5 h-64 min-w-0 sm:h-72">
                        <canvas
                            id="salesChart"
                            role="img"
                            aria-label="Daily sales chart for {{ $activeMonthLabel }}"
                            aria-describedby="sales-chart-summary"
                        >
                            Daily sales chart. Use the accessible table below for exact values.
                        </canvas>
                    </div>
                    <p id="sales-chart-state" class="alert alert-info mt-5" hidden>
                        The visual chart could not load. Exact daily values remain available in the table below.
                    </p>
                @else
                    <div class="empty-state mt-5">
                        <p class="empty-state-title">No sales recorded for {{ $activeMonthLabel }}</p>
                        <p class="empty-state-copy">Choose another month or record a sale to populate this view.</p>
                    </div>
                @endif

                <details class="mt-5 border-t border-divider pt-2">
                    <summary class="flex min-h-control cursor-pointer items-center text-app-label text-ink">
                        View daily sales table
                    </summary>
                    <div class="table-region mt-2">
                        <table class="table-soft">
                            <caption class="sr-only">Daily sales totals for {{ $activeMonthLabel }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col" data-numeric>Revenue</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($chartLabels as $index => $label)
                                    <tr>
                                        <td>{{ $label }}</td>
                                        <td data-numeric>₱{{ number_format((float) ($chartValues[$index] ?? 0), 2) }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="2" class="text-center text-ink-muted">No daily sales data is available.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </details>
            </div>
        </section>
    </div>

    @if ($chartHasData)
        <script>
            document.addEventListener('DOMContentLoaded', async function () {
                const canvas = document.getElementById('salesChart');
                const chartRegion = document.getElementById('sales-chart-region');
                const chartState = document.getElementById('sales-chart-state');

                if (!canvas || !chartRegion || !chartState) {
                    return;
                }

                const showFallback = () => {
                    chartRegion.hidden = true;
                    chartState.hidden = false;
                };

                const styles = window.getComputedStyle(document.documentElement);
                const color = (token, opacity = 1) => {
                    const channels = styles
                        .getPropertyValue(`--magjp-color-${token}`)
                        .trim()
                        .split(/\s+/)
                        .join(', ');

                    return `rgba(${channels}, ${opacity})`;
                };
                const currency = new Intl.NumberFormat('en-PH', {
                    style: 'currency',
                    currency: 'PHP',
                    maximumFractionDigits: 0,
                });
                const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

                try {
                    const ChartConstructor = await window.MAGJP?.loadChart?.();

                    if (typeof ChartConstructor !== 'function') {
                        throw new Error('Chart module unavailable.');
                    }

                    new ChartConstructor(canvas.getContext('2d'), {
                        type: 'line',
                        data: {
                            labels: @json($chartLabels),
                            datasets: [{
                                label: 'Recorded revenue',
                                data: @json($chartValues),
                                borderColor: color('primary'),
                                backgroundColor: color('primary', 0.1),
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
                            animation: reducedMotion ? false : { duration: 175 },
                            interaction: {
                                intersect: false,
                                mode: 'index',
                            },
                            plugins: {
                                legend: { display: false },
                                tooltip: {
                                    callbacks: {
                                        label: (context) => ` ${currency.format(context.parsed.y ?? 0)}`,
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
                                        callback: (value) => currency.format(value),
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

@php
    $otherTenants = max(0, $totalTenants - $activeTenants - $inactiveTenants);
    $chartSeries = collect($chartLabels)
        ->map(fn ($label, $index) => [
            'label' => $label,
            'value' => (int) ($chartValues[$index] ?? 0),
        ]);
    $chartTotal = $chartSeries->sum('value');
    $chartPeak = $chartSeries->sortByDesc('value')->first();
@endphp

<x-layouts.super-admin title="Platform overview">
    <div class="page-shell">
        <header class="flex flex-col gap-4 border-b border-divider pb-5 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="page-heading">Platform overview</h1>
                <p class="page-subheading">Review tenant health, recent registrations, and provisioning activity across MAGJP.</p>
            </div>

            <div class="flex flex-wrap gap-3">
                <x-button type="button" variant="secondary" onclick="window.location.reload()">
                    Refresh page
                </x-button>
                <x-button href="{{ route('admin.tenants.index') }}">
                    Manage tenants
                </x-button>
            </div>
        </header>

        <section class="overflow-hidden rounded-surface border border-divider" aria-labelledby="platform-totals-heading">
            <h2 id="platform-totals-heading" class="sr-only">Platform totals</h2>
            <dl class="grid gap-px bg-divider sm:grid-cols-2 lg:grid-cols-4">
                <div class="bg-surface px-4 py-4 sm:px-5">
                    <dt class="text-app-body-sm text-ink-muted">Registered tenants</dt>
                    <dd class="data-value mt-1 text-app-headline text-ink">{{ number_format($totalTenants) }}</dd>
                </div>
                <div class="bg-surface px-4 py-4 sm:px-5">
                    <dt class="text-app-body-sm text-ink-muted">Active tenants</dt>
                    <dd class="data-value mt-1 text-app-headline text-success">{{ number_format($activeTenants) }}</dd>
                </div>
                <div class="bg-surface px-4 py-4 sm:px-5">
                    <dt class="text-app-body-sm text-ink-muted">Inactive tenants</dt>
                    <dd class="data-value mt-1 text-app-headline text-ink">{{ number_format($inactiveTenants) }}</dd>
                </div>
                <div class="bg-surface px-4 py-4 sm:px-5">
                    <dt class="text-app-body-sm text-ink-muted">Registered this week</dt>
                    <dd class="data-value mt-1 text-app-headline text-ink">{{ number_format($newTenants) }}</dd>
                </div>
            </dl>
        </section>

        <div class="grid gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(18rem,1fr)]">
            <section class="overflow-hidden rounded-surface border border-divider bg-surface" aria-labelledby="tenant-growth-heading">
                <div class="border-b border-divider px-4 py-4 sm:px-5">
                    <h2 id="tenant-growth-heading" class="section-heading">Tenant registrations</h2>
                    <p class="section-description">New tenant records created during the available seven-day trend.</p>
                </div>

                @if ($chartTotal > 0)
                    <div class="grid gap-6 p-4 sm:p-5 lg:grid-cols-[minmax(0,1fr)_15rem]">
                        <div class="h-64 min-w-0">
                            <canvas
                                id="tenantChart"
                                class="h-full w-full"
                                role="img"
                                aria-label="Line chart of new tenant registrations"
                                aria-describedby="tenant-growth-summary"
                            >
                                Tenant registration trend. A data table follows the chart.
                            </canvas>
                            <p id="tenant-chart-state" class="alert alert-info" hidden>
                                The visual chart could not load. Exact registration values remain available in the table.
                            </p>
                        </div>

                        <div class="min-w-0">
                            <p id="tenant-growth-summary" class="text-app-body-sm text-ink-muted">
                                {{ number_format($chartTotal) }} {{ \Illuminate\Support\Str::plural('tenant', $chartTotal) }} registered in the displayed period.
                                @if ($chartPeak)
                                    Highest recorded day: {{ $chartPeak['label'] }} with {{ number_format($chartPeak['value']) }}.
                                @endif
                            </p>

                            <div class="mt-4 overflow-hidden rounded-control border border-divider">
                                <table class="w-full">
                                    <caption class="sr-only">Tenant registrations by recorded day</caption>
                                    <thead class="bg-surface-subtle">
                                        <tr>
                                            <th scope="col" class="px-3 py-2 text-left text-app-label text-ink">Date</th>
                                            <th scope="col" class="px-3 py-2 text-right text-app-label text-ink">New</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-divider">
                                        @foreach ($chartSeries as $point)
                                            <tr>
                                                <th scope="row" class="px-3 py-2 text-left text-app-body-sm font-normal text-ink-muted">{{ $point['label'] }}</th>
                                                <td class="tabular-data px-3 py-2 text-right text-app-body-sm text-ink">{{ number_format($point['value']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                @else
                    <div class="p-4 sm:p-5">
                        <div class="empty-state">
                            <h3 class="empty-state-title">No registrations in this period</h3>
                            <p class="empty-state-copy">The trend will appear after a tenant record is created during the displayed period.</p>
                        </div>
                    </div>
                @endif
            </section>

            <section class="overflow-hidden rounded-surface border border-divider bg-surface" aria-labelledby="tenant-health-heading">
                <div class="border-b border-divider px-4 py-4 sm:px-5">
                    <h2 id="tenant-health-heading" class="section-heading">Tenant health</h2>
                    <p class="section-description">Current tenant lifecycle states that need platform attention.</p>
                </div>

                <dl class="divide-y divide-divider">
                    <div class="flex min-h-14 items-center justify-between gap-4 px-4 py-3 sm:px-5">
                        <dt><x-badge status="active">Active</x-badge></dt>
                        <dd class="data-value text-app-title text-ink">{{ number_format($activeTenants) }}</dd>
                    </div>
                    <div class="flex min-h-14 items-center justify-between gap-4 px-4 py-3 sm:px-5">
                        <dt><x-badge status="inactive">Inactive</x-badge></dt>
                        <dd class="data-value text-app-title text-ink">{{ number_format($inactiveTenants) }}</dd>
                    </div>
                    <div class="flex min-h-14 items-center justify-between gap-4 px-4 py-3 sm:px-5">
                        <dt>
                            <span class="text-app-label text-ink">Other lifecycle states</span>
                            <span class="mt-0.5 block text-app-body-sm text-ink-muted">Pending, provisioning, or failed</span>
                        </dt>
                        <dd class="data-value text-app-title text-ink">{{ number_format($otherTenants) }}</dd>
                    </div>
                </dl>

                <div class="border-t border-divider bg-surface-subtle p-4 sm:px-5">
                    <x-button href="{{ route('admin.reports.index') }}" variant="secondary" class="w-full">
                        View activity summary
                    </x-button>
                </div>
            </section>
        </div>

        <section class="overflow-hidden rounded-surface border border-divider bg-surface" aria-labelledby="recent-tenants-heading">
            <div class="flex flex-col gap-3 border-b border-divider px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                <div>
                    <h2 id="recent-tenants-heading" class="section-heading">Recent tenants</h2>
                    <p class="section-description">The six most recently registered tenant workspaces.</p>
                </div>
                <x-button href="{{ route('admin.tenants.index') }}" variant="secondary">
                    View all tenants
                </x-button>
            </div>

            @if ($recentTenants->isEmpty())
                <div class="p-4 sm:p-5">
                    <div class="empty-state">
                        <h3 class="empty-state-title">No tenants registered</h3>
                        <p class="empty-state-copy">Create a tenant workspace to begin provisioning and platform monitoring.</p>
                    </div>
                </div>
            @else
                <ul class="divide-y divide-divider">
                    @foreach ($recentTenants as $tenant)
                        <li class="flex flex-col gap-3 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                            <div class="min-w-0">
                                <p class="break-words text-app-label text-ink">{{ $tenant->shop_name }}</p>
                                <p class="mt-0.5 break-words text-app-body-sm text-ink-muted">{{ $tenant->owner_name }}</p>
                            </div>

                            <div class="flex flex-wrap items-center gap-3 sm:justify-end">
                                <x-badge status="{{ $tenant->status }}">
                                    {{ ucfirst(str_replace('_', ' ', $tenant->status)) }}
                                </x-badge>
                                <time class="text-app-body-sm text-ink-muted" datetime="{{ $tenant->created_at->toIso8601String() }}">
                                    {{ $tenant->created_at->format('M d, Y') }}
                                </time>
                                <a href="{{ route('admin.tenants.show', $tenant->id) }}" class="action-link">
                                    View tenant
                                </a>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    @if ($chartTotal > 0)
        <script>
            document.addEventListener('DOMContentLoaded', async function () {
                const canvas = document.getElementById('tenantChart');
                const chartState = document.getElementById('tenant-chart-state');

                if (!canvas || !chartState) {
                    return;
                }

                const showFallback = () => {
                    canvas.hidden = true;
                    chartState.hidden = false;
                };
                const styles = window.getComputedStyle(document.documentElement);
                const color = (token, opacity = null) => {
                    const channels = styles.getPropertyValue(`--magjp-color-${token}`).trim();

                    return opacity === null
                        ? `rgb(${channels})`
                        : `rgb(${channels} / ${opacity})`;
                };

                try {
                    const ChartConstructor = await window.MAGJP?.loadChart?.();

                    if (typeof ChartConstructor !== 'function') {
                        throw new Error('Chart module unavailable.');
                    }

                    new ChartConstructor(canvas, {
                        type: 'line',
                        data: {
                            labels: @json($chartLabels),
                            datasets: [{
                                label: 'New tenants',
                                data: @json($chartValues),
                                borderColor: color('primary'),
                                backgroundColor: color('primary'),
                                borderWidth: 2,
                                pointBackgroundColor: color('primary'),
                                pointBorderColor: color('surface'),
                                pointBorderWidth: 2,
                                pointRadius: 3,
                                pointHoverRadius: 5,
                                tension: 0.25,
                            }],
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: window.matchMedia('(prefers-reduced-motion: reduce)').matches
                                ? false
                                : { duration: 175 },
                            plugins: {
                                legend: {
                                    display: false,
                                },
                                tooltip: {
                                    displayColors: false,
                                },
                            },
                            scales: {
                                x: {
                                    grid: {
                                        display: false,
                                    },
                                    ticks: {
                                        color: color('ink-muted'),
                                    },
                                },
                                y: {
                                    beginAtZero: true,
                                    grid: {
                                        color: color('divider'),
                                    },
                                    ticks: {
                                        color: color('ink-muted'),
                                        precision: 0,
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
</x-layouts.super-admin>

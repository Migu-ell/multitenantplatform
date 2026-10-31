<x-layouts.super-admin :hide-header="true" :sidebar-footer-profile="true">
    <div class="mx-auto flex max-w-7xl flex-col gap-4">
        <section aria-labelledby="dashboard-title" class="workspace-hero rounded-xl bg-slate-950 p-6 text-white shadow-sm">
            <div class="workspace-hero-grid flex flex-col gap-4 xl:flex-row xl:items-center xl:justify-between">
                <div class="workspace-hero-copy">
                    <p class="workspace-mobile-redundant text-xs font-semibold uppercase tracking-[0.18em] text-cyan-300">Super Admin Dashboard</p>
                    <h1 id="dashboard-title" class="mt-2 text-2xl font-semibold">Platform Dashboard</h1>
                    <p class="workspace-mobile-redundant mt-2 max-w-2xl text-sm leading-6 text-slate-300">Review tenant registrations and account status.</p>
                    <p class="mt-2 text-xs text-slate-300">Updated {{ now()->timezone('Asia/Manila')->format('g:i A') }} PHT</p>
                </div>
                <div class="workspace-hero-actions flex shrink-0 flex-wrap items-center gap-3">
                    <a href="{{ route('admin.reports.index') }}" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-cyan-300 px-4 py-2 text-sm font-semibold text-slate-950 transition hover:bg-cyan-200 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-cyan-300">
                        <i class="fas fa-file-alt" aria-hidden="true"></i>
                        View Reports
                    </a>
                    <button type="button" onclick="window.location.reload()" aria-label="Refresh dashboard" title="Refresh dashboard" class="workspace-summary-refresh inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-white/30 text-white transition hover:bg-white/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-cyan-300">
                        <x-lucide name="refresh-cw" class="h-4 w-4" aria-hidden="true" />
                    </button>
                </div>
            </div>
        </section>

        <dl aria-label="Tenant overview" class="grid grid-cols-2 gap-4 xl:grid-cols-4">
            <div class="metric-card">
                <dt class="flex items-center justify-between gap-3">
                    <span class="metric-card-label">Total Tenants</span>
                    <span aria-hidden="true" class="metric-card-icon bg-cyan-50 text-cyan-700"><i class="fas fa-layer-group"></i></span>
                </dt>
                <dd class="metric-card-value">{{ $totalTenants }}</dd>
            </div>
            <div class="metric-card">
                <dt class="flex items-center justify-between gap-3">
                    <span class="metric-card-label">Active</span>
                    <span aria-hidden="true" class="metric-card-icon bg-emerald-50 text-emerald-700"><i class="fas fa-check"></i></span>
                </dt>
                <dd class="metric-card-value">{{ $activeTenants }}</dd>
            </div>
            <div class="metric-card">
                <dt class="flex items-center justify-between gap-3">
                    <span class="metric-card-label">Inactive</span>
                    <span aria-hidden="true" class="metric-card-icon bg-slate-100 text-slate-700"><i class="fas fa-pause"></i></span>
                </dt>
                <dd class="metric-card-value">{{ $inactiveTenants }}</dd>
            </div>
            <div class="metric-card">
                <dt class="flex items-center justify-between gap-3">
                    <span class="metric-card-label">New This Month</span>
                    <span aria-hidden="true" class="metric-card-icon bg-amber-50 text-amber-700"><i class="fas fa-bolt"></i></span>
                </dt>
                <dd class="metric-card-value">{{ $newTenants }}</dd>
            </div>
        </dl>

        <div class="grid grid-cols-1 gap-4 xl:grid-cols-3">
            <section aria-labelledby="registrations-heading" class="workspace-panel flex h-96 min-w-0 flex-col overflow-hidden xl:col-span-2">
                <div class="shrink-0 border-b border-slate-100 px-5 py-4">
                    <h2 id="registrations-heading" class="workspace-panel-title">Tenant Registrations</h2>
                    <p class="workspace-panel-description">Monthly registrations from {{ $chartLabels[0] }} to {{ $chartLabels[11] }}.</p>
                </div>
                <div class="min-h-0 flex-1 p-5">
                    <canvas id="tenantChart" role="img" aria-label="Monthly tenant registrations from {{ $chartLabels[0] }} to {{ $chartLabels[11] }}. {{ array_sum($chartValues) }} registrations." class="h-full w-full"></canvas>
                    <table class="sr-only">
                        <caption>Monthly tenant registrations</caption>
                        <thead><tr><th scope="col">Month</th><th scope="col">Registrations</th></tr></thead>
                        <tbody>
                            @forelse ($chartLabels as $index => $label)
                                <tr><th scope="row">{{ $label }}</th><td>{{ $chartValues[$index] }}</td></tr>
                            @empty
                                <tr><td colspan="2">No new registrations in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <section aria-labelledby="recent-registrations-heading" class="workspace-panel flex h-96 min-w-0 flex-col overflow-hidden">
                <div class="shrink-0 border-b border-slate-100 px-5 py-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 id="recent-registrations-heading" class="workspace-panel-title">Recent Registrations</h2>
                        <a href="{{ route('admin.tenants.index') }}" class="inline-flex min-h-11 items-center rounded text-sm font-semibold text-teal-700 underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">View all tenants</a>
                    </div>
                    <p class="workspace-panel-description">Newest shop accounts.</p>
                </div>
                <div tabindex="0" role="region" aria-label="Recent tenant registrations" class="min-h-0 flex-1 space-y-3 overflow-y-auto p-5 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-teal-700">
                    @forelse ($recentTenants as $tenant)
                        <div class="border-b border-slate-200 pb-4 last:border-0 last:pb-0">
                            <div class="flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold text-slate-900">{{ $tenant->shop_name }}</p>
                                    <p class="truncate text-sm text-slate-600">{{ $tenant->owner_name }}</p>
                                </div>
                                <x-badge status="{{ $tenant->status }}">{{ ucfirst($tenant->status) }}</x-badge>
                            </div>
                            <p class="mt-2 text-xs text-slate-500">Joined {{ $tenant->created_at->format('M d, Y') }}</p>
                        </div>
                    @empty
                        <p class="text-sm text-slate-500">No recent registrations found.</p>
                    @endforelse
                </div>
            </section>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const ctx = document.getElementById('tenantChart');
            if (!ctx) return;

            new Chart(ctx, {
                type: 'line',
                data: {
                    labels: @json($chartLabels),
                    datasets: [{
                        label: 'Registered tenants',
                        data: @json($chartValues),
                        borderColor: '#0f766e',
                        backgroundColor: 'rgba(15, 118, 110, 0.08)',
                        borderWidth: 2,
                        pointBackgroundColor: '#0f766e',
                        pointRadius: 3,
                        pointHoverRadius: 5,
                        fill: true,
                        tension: 0,
                    }],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { intersect: false, mode: 'index' },
                    plugins: { legend: { display: false } },
                    scales: {
                        x: { grid: { display: false }, ticks: { color: '#475569', maxRotation: 45, minRotation: 0 } },
                        y: { beginAtZero: true, grid: { color: 'rgba(148, 163, 184, 0.2)' }, ticks: { color: '#64748b', precision: 0 } },
                    },
                },
            });
        });
    </script>
</x-layouts.super-admin>

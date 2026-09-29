<x-layouts.super-admin :hide-header="true" :sidebar-footer-profile="true" :fixed-viewport="true">
    <div class="mx-auto flex h-full min-h-0 max-w-7xl flex-col gap-4">
        <section class="shrink-0 overflow-hidden rounded-2xl bg-slate-950 px-5 py-5 text-white shadow-sm ring-1 ring-slate-900/10 sm:px-6">
            <div class="grid gap-5 lg:grid-cols-[1.35fr_1fr] lg:items-center">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-cyan-300">Super Admin Dashboard</p>
                    <h1 class="mt-2 text-2xl font-semibold tracking-tight sm:text-3xl">Platform Overview</h1>
                    <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-300">Monitor tenant health, growth, and platform activity from one focused control center.</p>
                    <div class="mt-4 flex flex-wrap gap-3">
                        <x-button type="button" variant="secondary" onclick="window.location.reload()" class="border-white/10 bg-white/[0.06] text-white hover:bg-white/[0.1]">
                            <i class="fas fa-sync-alt"></i>
                            Refresh
                        </x-button>
                        <x-button href="{{ route('admin.reports.index') }}" variant="primary">
                            <i class="fas fa-file-alt"></i>
                            View Reports
                        </x-button>
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="rounded-2xl bg-white/[0.06] p-4 shadow-sm ring-1 ring-white/10 backdrop-blur">
                        <p class="text-xs font-semibold uppercase tracking-[0.14em] text-cyan-300">Total Tenants</p>
                        <p class="mt-3 text-3xl font-semibold">{{ $totalTenants }}</p>
                        <p class="mt-1 text-sm text-slate-300">Registered shops</p>
                    </div>
                    <div class="rounded-2xl bg-white/[0.06] p-4 shadow-sm ring-1 ring-white/10 backdrop-blur">
                        <p class="text-xs font-semibold uppercase tracking-[0.14em] text-cyan-300">Active Tenants</p>
                        <p class="mt-3 text-3xl font-semibold">{{ $activeTenants }}</p>
                        <p class="mt-1 text-sm text-slate-300">Live workspaces</p>
                    </div>
                </div>
            </div>
        </section>

        <div class="grid shrink-0 grid-cols-2 gap-3 xl:grid-cols-4">
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <div class="flex items-center justify-between gap-3">
                    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Total Tenants</p>
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-cyan-50 text-cyan-700"><i class="fas fa-layer-group"></i></span>
                </div>
                <p class="mt-3 text-2xl font-semibold text-slate-950">{{ $totalTenants }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <div class="flex items-center justify-between gap-3">
                    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Active</p>
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700"><i class="fas fa-check"></i></span>
                </div>
                <p class="mt-3 text-2xl font-semibold text-slate-950">{{ $activeTenants }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <div class="flex items-center justify-between gap-3">
                    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Inactive</p>
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-100 text-slate-700"><i class="fas fa-pause"></i></span>
                </div>
                <p class="mt-3 text-2xl font-semibold text-slate-950">{{ $inactiveTenants }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <div class="flex items-center justify-between gap-3">
                    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">New This Week</p>
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-50 text-amber-700"><i class="fas fa-bolt"></i></span>
                </div>
                <p class="mt-3 text-2xl font-semibold text-slate-950">{{ $newTenants }}</p>
            </div>
        </div>

        <div class="grid min-h-0 flex-1 grid-cols-1 gap-4 xl:grid-cols-3">
            <section class="flex min-h-0 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm xl:col-span-2">
                <div class="shrink-0 border-b border-slate-100 px-5 py-4">
                    <h2 class="text-base font-semibold text-slate-950">Tenant Growth</h2>
                    <p class="mt-1 text-sm text-slate-500">New tenant registrations over the last 7 days.</p>
                </div>
                <div class="min-h-0 flex-1 p-5">
                    <canvas id="tenantChart" class="h-full w-full"></canvas>
                </div>
            </section>

            <section class="flex min-h-0 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="shrink-0 border-b border-slate-100 px-5 py-4">
                    <h2 class="text-base font-semibold text-slate-950">Recent Registrations</h2>
                    <p class="mt-1 text-sm text-slate-500">Latest tenant workspace requests.</p>
                </div>
                <div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-5">
                    @forelse ($recentTenants as $tenant)
                        <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4">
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
                        label: 'New Tenants',
                        data: @json($chartValues),
                        backgroundColor: 'rgba(20, 184, 166, 0.16)',
                        borderColor: 'rgba(20, 184, 166, 1)',
                        borderWidth: 2,
                        fill: true,
                        tension: 0.35,
                        pointRadius: 4,
                        pointBackgroundColor: 'rgba(20, 184, 166, 1)',
                    }],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: {
                        x: { grid: { display: false }, ticks: { color: '#64748b' } },
                        y: { beginAtZero: true, grid: { color: 'rgba(148, 163, 184, 0.2)' }, ticks: { color: '#64748b', precision: 0 } },
                    },
                },
            });
        });
    </script>
</x-layouts.super-admin>

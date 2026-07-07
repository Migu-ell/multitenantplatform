<x-layouts.super-admin :fixed-viewport="true">
    @php
        $activeFilters = collect([request('q'), request('tenant_id'), request('status')])->filter()->count();
    @endphp

    <div class="mx-auto flex h-full min-h-0 max-w-7xl flex-col gap-4">
        <section class="shrink-0 overflow-hidden rounded-2xl bg-slate-950 px-5 py-5 text-white shadow-sm ring-1 ring-slate-900/10 sm:px-6">
            <div class="grid gap-5 lg:grid-cols-[1.35fr_auto] lg:items-center">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-cyan-300">Tenant Monitoring</p>
                    <h1 class="mt-2 text-2xl font-semibold tracking-tight sm:text-3xl">Activity Logs</h1>
                    <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-300">Monitor tenant registrations, status changes, and profile updates from one focused activity timeline.</p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <button type="button"
                            x-data
                            @click="$dispatch('open-modal', 'activity-filter')"
                            class="relative inline-flex h-11 w-11 items-center justify-center rounded-xl border border-white/10 bg-white/[0.06] text-white shadow-sm transition hover:bg-white/[0.1] focus:outline-none focus:ring-4 focus:ring-cyan-300/20"
                            aria-label="Open activity filters"
                            title="Filter activity logs">
                        <i class="fas fa-filter text-sm"></i>
                        @if ($activeFilters)
                            <span class="absolute -right-1 -top-1 flex h-5 w-5 items-center justify-center rounded-full bg-emerald-500 text-[10px] font-bold text-white">{{ $activeFilters }}</span>
                        @endif
                    </button>
                    <x-button href="{{ route('admin.reports.export') }}" variant="primary">
                        <i class="fas fa-file-export"></i>
                        Export
                    </x-button>
                </div>
            </div>
        </section>

        <div class="grid shrink-0 gap-3 sm:grid-cols-3">
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Total Tenants</p>
                <p class="mt-2 text-2xl font-semibold text-slate-950">{{ $totalTenants }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Active Tenants</p>
                <p class="mt-2 text-2xl font-semibold text-emerald-700">{{ $activeTenants }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Inactive Tenants</p>
                <p class="mt-2 text-2xl font-semibold text-slate-700">{{ $inactiveTenants }}</p>
            </div>
        </div>

        <div class="grid min-h-0 flex-1 grid-cols-1 gap-4 xl:grid-cols-[1fr_320px]">
            <section class="flex min-h-0 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                    <div>
                        <h2 class="text-base font-semibold text-slate-950">Tenant Activity Timeline</h2>
                        <p class="mt-1 text-sm text-slate-500">{{ $activityLogs->count() }} activity entries found.</p>
                    </div>
                    @if ($activeFilters)
                        <a href="{{ route('admin.reports.index') }}" class="inline-flex items-center justify-center rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50">Clear filters</a>
                    @endif
                </div>

                <div class="min-h-0 flex-1 overflow-y-auto p-5">
                    <div class="space-y-3">
                        @forelse ($activityLogs as $log)
                            @php
                                $toneClasses = match($log['tone']) {
                                    'emerald' => 'bg-emerald-50 text-emerald-700 ring-emerald-100',
                                    'amber' => 'bg-amber-50 text-amber-700 ring-amber-100',
                                    'cyan' => 'bg-cyan-50 text-cyan-700 ring-cyan-100',
                                    default => 'bg-slate-100 text-slate-700 ring-slate-200',
                                };
                            @endphp
                            <article class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm transition hover:border-slate-300">
                                <div class="flex gap-4">
                                    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl ring-1 {{ $toneClasses }}">
                                        <i class="fas {{ $log['icon'] }} text-sm"></i>
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-start justify-between gap-3">
                                            <div class="min-w-0">
                                                <p class="text-sm font-semibold text-slate-950">{{ $log['action'] }}</p>
                                                <p class="mt-1 truncate text-sm text-slate-600">{{ $log['tenant_name'] }} • {{ $log['owner_name'] }}</p>
                                            </div>
                                            <div class="flex items-center gap-2">
                                                <x-badge status="{{ $log['status'] }}">{{ ucfirst($log['status']) }}</x-badge>
                                                <span class="text-xs font-medium text-slate-500">{{ $log['occurred_at']->format('M d, Y g:i A') }}</span>
                                            </div>
                                        </div>
                                        <p class="mt-3 text-sm leading-6 text-slate-600">{{ $log['details'] }}</p>
                                        <div class="mt-3 flex flex-wrap gap-2 text-xs text-slate-500">
                                            <span class="rounded-full bg-slate-100 px-2.5 py-1">ID: {{ $log['tenant_id'] }}</span>
                                            <span class="rounded-full bg-slate-100 px-2.5 py-1">{{ $log['email'] }}</span>
                                        </div>
                                    </div>
                                </div>
                            </article>
                        @empty
                            <div class="rounded-2xl border border-dashed border-slate-300 p-8 text-center">
                                <p class="text-sm font-semibold text-slate-900">No activity logs found</p>
                                <p class="mt-2 text-sm text-slate-500">Try clearing the filters or searching for another tenant.</p>
                            </div>
                        @endforelse
                    </div>
                </div>
            </section>

            <aside class="hidden min-h-0 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm xl:flex">
                <div class="shrink-0 border-b border-slate-100 px-5 py-4">
                    <h2 class="text-base font-semibold text-slate-950">Status Summary</h2>
                    <p class="mt-1 text-sm text-slate-500">Tenant state distribution.</p>
                </div>
                <div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-5">
                    @foreach($tenantsByStatus as $status)
                        <div class="flex items-center justify-between rounded-2xl bg-slate-50 p-4 text-sm text-slate-700">
                            <span class="font-medium">{{ ucfirst($status->status) }}</span>
                            <span class="font-semibold text-slate-950">{{ $status->total }}</span>
                        </div>
                    @endforeach
                </div>
            </aside>
        </div>
    </div>

    <x-modal name="activity-filter" maxWidth="lg" focusable>
        <form method="GET" action="{{ route('admin.reports.index') }}" class="p-6">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-emerald-700">Activity Filters</p>
                    <h2 class="mt-1 text-xl font-semibold text-slate-950">Find tenant activity</h2>
                    <p class="mt-2 text-sm leading-6 text-slate-500">Search a tenant, choose a specific workspace, or filter logs by tenant status.</p>
                </div>
                <button type="button" x-data @click="$dispatch('close-modal', 'activity-filter')" class="inline-flex h-9 w-9 items-center justify-center rounded-xl text-slate-400 transition hover:bg-slate-100 hover:text-slate-700" aria-label="Close filter modal">
                    <i class="fas fa-times text-sm"></i>
                </button>
            </div>

            <div class="mt-6 grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-input-label for="q" value="Search activity logs" />
                    <x-text-input id="q" name="q" value="{{ request('q') }}" class="mt-2 block w-full" type="search" placeholder="Search tenant, owner, email, status, or activity" />
                </div>
                <div>
                    <x-input-label for="tenant_id" value="Specific tenant" />
                    <select id="tenant_id" name="tenant_id" class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm font-medium text-slate-950 shadow-sm transition focus:border-emerald-500 focus:outline-none focus:ring-4 focus:ring-emerald-500/10">
                        <option value="">All tenants</option>
                        @foreach ($tenantOptions as $tenant)
                            <option value="{{ $tenant->id }}" {{ request('tenant_id') === $tenant->id ? 'selected' : '' }}>{{ $tenant->shop_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <x-input-label for="status" value="Tenant status" />
                    <select id="status" name="status" class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm font-medium text-slate-950 shadow-sm transition focus:border-emerald-500 focus:outline-none focus:ring-4 focus:ring-emerald-500/10">
                        <option value="">All statuses</option>
                        <option value="active" {{ request('status') === 'active' ? 'selected' : '' }}>Active</option>
                        <option value="inactive" {{ request('status') === 'inactive' ? 'selected' : '' }}>Inactive</option>
                    </select>
                </div>
            </div>

            <div class="mt-6 flex items-center justify-end gap-3 border-t border-slate-100 pt-5">
                <a href="{{ route('admin.reports.index') }}" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-600 transition hover:bg-slate-100 hover:text-slate-950">Reset</a>
                <x-primary-button>
                    Apply filters
                </x-primary-button>
            </div>
        </form>
    </x-modal>
</x-layouts.super-admin>

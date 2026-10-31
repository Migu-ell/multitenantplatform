<x-layouts.super-admin :fixed-viewport="true" :mobile-reports="true">
    <div class="reports-page mx-auto flex h-full min-h-0 max-w-7xl flex-col gap-4">
        <header class="workspace-hero shrink-0 rounded-lg bg-slate-950 p-6 text-white">
            <p class="workspace-mobile-redundant text-xs font-semibold uppercase tracking-widest text-cyan-300">Tenant Monitoring</p>
            <div class="workspace-mobile-heading-row mt-2 flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-2xl font-semibold">Tenant Reports</h1>
                <p class="text-sm text-slate-300">{{ number_format($tenants->total()) }} {{ $tenants->total() === 1 ? 'tenant' : 'tenants' }}</p>
            </div>
        </header>

        <form method="GET" action="{{ route('admin.reports.index') }}" role="search" class="reports-search flex shrink-0 flex-wrap items-end gap-3">
            <div class="reports-search-input min-w-0 flex-1 basis-64">
                <label for="monitoring-tenant-search" class="sr-only">Search tenants</label>
                <input id="monitoring-tenant-search" name="q" type="search" maxlength="150" value="{{ $filters['q'] ?? '' }}" placeholder="Search shop, owner or email" class="form-control min-h-11 w-full">
            </div>
            <div class="min-w-40">
                <label for="monitoring-status" class="sr-only">Tenant status</label>
                <select id="monitoring-status" name="status" class="form-control min-h-11 w-full pr-10">
                    <option value="">All statuses</option>
                    @foreach (\App\Actions\Reports\BuildTenantActivityReport::STATUSES as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ ucfirst($status) }}</option>
                    @endforeach
                </select>
            </div>
            @foreach (collect($filters)->except(['q', 'status']) as $key => $value)
                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @endforeach
            <button type="submit" class="btn-icon" aria-label="Search tenants" title="Search tenants"><i class="fas fa-search" aria-hidden="true"></i></button>
            @if (collect($filters)->filter(fn ($value) => filled($value))->isNotEmpty())
                <a href="{{ route('admin.reports.index') }}" class="btn-secondary">Clear filters</a>
            @endif
        </form>

        <section class="reports-panel workspace-panel flex min-h-0 flex-1 flex-col overflow-hidden" aria-labelledby="monitored-tenants-heading">
            <div class="shrink-0 border-b border-slate-200 px-5 py-4">
                <h2 id="monitored-tenants-heading" class="workspace-panel-title">Tenants</h2>
            </div>
            <div class="reports-feed min-h-0 flex-1 overflow-y-auto focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700" role="region" aria-label="Tenant monitoring list" tabindex="0">
                <ul class="divide-y divide-slate-200">
                    @forelse ($tenants as $tenant)
                        <li>
                            <a href="{{ route('admin.reports.index', [...$filters, 'tenant_id' => $tenant->id]) }}" class="reports-tenant-row flex flex-wrap items-center gap-4 px-5 py-5 transition hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-teal-700" aria-label="View activities for {{ $tenant->shop_name }}">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-teal-50 text-teal-800" aria-hidden="true"><i class="fas fa-store"></i></span>
                                <span class="reports-tenant-identity min-w-0 flex-1 basis-40">
                                    <span class="block break-words text-sm font-semibold text-slate-950">{{ $tenant->shop_name }}{{ $tenant->trashed() ? ' (Deleted)' : '' }}</span>
                                    <span class="mt-1 block break-words text-sm text-slate-600">{{ $tenant->owner_name }}</span>
                                </span>
                                <span class="reports-tenant-status text-xs font-medium {{ $tenant->status === 'active' ? 'text-emerald-800' : 'text-slate-600' }}">{{ ucfirst($tenant->status) }}</span>
                                <span class="reports-tenant-count min-w-40 text-sm text-slate-600">
                                    <span class="block font-medium text-slate-900">{{ number_format($tenant->activity_count ?? 0) }} {{ (int) $tenant->activity_count === 1 ? 'activity' : 'activities' }}</span>
                                    <span class="mt-1 block text-xs">{{ $tenant->last_activity_at ? \Carbon\CarbonImmutable::parse($tenant->last_activity_at, 'UTC')->setTimezone('Asia/Manila')->format('M d, Y · g:i A') : 'No recorded activity' }}</span>
                                </span>
                                <i class="reports-tenant-chevron fas fa-chevron-right text-xs text-slate-500" aria-hidden="true"></i>
                            </a>
                        </li>
                    @empty
                        <li class="px-5 py-12 text-center text-sm text-slate-600">No tenants match these filters.</li>
                    @endforelse
                </ul>
            </div>
            <div class="shrink-0 border-t border-slate-200 px-5 py-3">
                <x-analytics-pagination :paginator="$tenants" label="Tenant monitoring pages" :show-controls="true" />
            </div>
        </section>
    </div>
</x-layouts.super-admin>

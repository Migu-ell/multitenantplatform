@php
    $activeFilters = collect([request('q'), request('tenant_id'), request('status')])->filter()->count();
    $knownStatuses = [
        'active' => 'Active',
        'inactive' => 'Inactive',
        'pending' => 'Pending',
        'provisioning' => 'Provisioning',
        'failed' => 'Failed',
    ];
    $statusTotals = $tenantsByStatus->mapWithKeys(
        fn ($status) => [(string) $status->status => (int) $status->total]
    );
    $otherTenants = max(0, $totalTenants - $activeTenants - $inactiveTenants);
@endphp

<x-layouts.super-admin title="Platform activity summary">
    <div class="page-shell">
        <header class="border-b border-divider pb-5">
            <h1 class="page-heading">Platform activity summary</h1>
            <p class="page-subheading">Review tenant lifecycle snapshots using current platform records.</p>
        </header>

        <div class="alert alert-info" role="note">
            Entries use tenant creation and update timestamps. They summarize recent record activity and are not a durable audit log.
        </div>

        <section class="overflow-hidden rounded-surface border border-divider" aria-labelledby="activity-totals-heading">
            <h2 id="activity-totals-heading" class="sr-only">Tenant totals</h2>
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
                    <dt class="text-app-body-sm text-ink-muted">Other lifecycle states</dt>
                    <dd class="data-value mt-1 text-app-headline text-ink">{{ number_format($otherTenants) }}</dd>
                </div>
            </dl>
        </section>

        <section class="rounded-surface border border-divider bg-surface p-4 sm:p-5" aria-labelledby="activity-filters-heading">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 id="activity-filters-heading" class="section-heading">Filter activity</h2>
                    <p class="section-description">Search tenant details or narrow the summary by workspace and lifecycle status.</p>
                </div>
                @if ($activeFilters > 0)
                    <x-badge status="in_progress">
                        {{ $activeFilters }} {{ \Illuminate\Support\Str::plural('filter', $activeFilters) }} applied
                    </x-badge>
                @endif
            </div>

            <form method="GET" action="{{ route('admin.reports.index') }}" class="mt-5 grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(12rem,1fr)_minmax(12rem,1fr)_auto] lg:items-end">
                <div class="field-group">
                    <label for="q" class="form-label">Search tenant activity</label>
                    <input
                        id="q"
                        name="q"
                        type="search"
                        value="{{ request('q') }}"
                        class="form-control w-full"
                        placeholder="Shop, owner, email, status, or activity"
                    >
                </div>

                <div class="field-group">
                    <label for="tenant_id" class="form-label">Tenant</label>
                    <select id="tenant_id" name="tenant_id" class="form-control w-full">
                        <option value="">All tenants</option>
                        @foreach ($tenantOptions as $tenant)
                            <option
                                value="{{ $tenant->id }}"
                                @selected((string) request('tenant_id') === (string) $tenant->id)
                            >
                                {{ $tenant->shop_name }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="field-group">
                    <label for="status" class="form-label">Lifecycle status</label>
                    <select id="status" name="status" class="form-control w-full">
                        <option value="">All statuses</option>
                        @foreach ($knownStatuses as $value => $label)
                            <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="flex flex-wrap gap-3 lg:justify-end">
                    @if ($activeFilters > 0)
                        <x-button href="{{ route('admin.reports.index') }}" variant="secondary">
                            Clear
                        </x-button>
                    @endif
                    <x-button type="submit">
                        Apply filters
                    </x-button>
                </div>
            </form>
        </section>

        <section class="overflow-hidden rounded-surface border border-divider bg-surface" aria-labelledby="status-summary-heading">
            <div class="border-b border-divider px-4 py-4 sm:px-5">
                <h2 id="status-summary-heading" class="section-heading">Lifecycle status summary</h2>
                <p class="section-description">Current tenant count for every supported platform state.</p>
            </div>

            <dl class="grid gap-px bg-divider sm:grid-cols-2 lg:grid-cols-5">
                @foreach ($knownStatuses as $status => $label)
                    <div class="flex items-center justify-between gap-3 bg-surface px-4 py-4 lg:block lg:px-5">
                        <dt><x-badge status="{{ $status }}">{{ $label }}</x-badge></dt>
                        <dd class="data-value text-app-title text-ink lg:mt-3">{{ number_format($statusTotals->get($status, 0)) }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>

        <section class="overflow-hidden rounded-surface border border-divider bg-surface" aria-labelledby="recent-activity-heading">
            <div class="flex flex-col gap-2 border-b border-divider px-4 py-4 sm:flex-row sm:items-end sm:justify-between sm:px-5">
                <div>
                    <h2 id="recent-activity-heading" class="section-heading">Recent tenant activity</h2>
                    <p class="section-description">Creation and latest-update snapshots for matching tenants.</p>
                </div>
                <p class="text-app-body-sm text-ink-muted" aria-live="polite">
                    {{ number_format($activityLogs->count()) }} {{ \Illuminate\Support\Str::plural('entry', $activityLogs->count()) }}
                </p>
            </div>

            @if ($activityLogs->isEmpty())
                <div class="p-4 sm:p-5">
                    <div class="empty-state">
                        <h3 class="empty-state-title">No matching tenant activity</h3>
                        <p class="empty-state-copy">
                            @if ($activeFilters > 0)
                                Change or clear the filters to review other tenant records.
                            @else
                                Activity appears after a tenant record is created or updated.
                            @endif
                        </p>
                        @if ($activeFilters > 0)
                            <div class="mt-4">
                                <x-button href="{{ route('admin.reports.index') }}" variant="secondary">
                                    Clear filters
                                </x-button>
                            </div>
                        @endif
                    </div>
                </div>
            @else
                <ol class="divide-y divide-divider">
                    @foreach ($activityLogs as $log)
                        @php
                            $statusLabel = ucfirst(str_replace('_', ' ', (string) $log['status']));
                            $displayAction = match ($log['action']) {
                                'Tenant registered' => 'Tenant registered',
                                'Tenant profile updated' => 'Tenant profile updated',
                                default => 'Tenant status recorded',
                            };
                            $occurredAt = $log['occurred_at'];
                        @endphp

                        <li>
                            <article class="px-4 py-5 sm:px-5">
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <h3 class="text-app-title text-ink">{{ $displayAction }}</h3>
                                            <x-badge status="{{ $log['status'] }}">{{ $statusLabel }}</x-badge>
                                        </div>
                                        <p class="mt-1 break-words text-app-label text-ink">{{ $log['tenant_name'] }}</p>
                                    </div>

                                    @if ($occurredAt)
                                        <time
                                            class="shrink-0 text-app-body-sm text-ink-muted"
                                            datetime="{{ $occurredAt->toIso8601String() }}"
                                        >
                                            {{ $occurredAt->format('M d, Y g:i A') }}
                                        </time>
                                    @else
                                        <span class="shrink-0 text-app-body-sm text-ink-muted">Timestamp unavailable</span>
                                    @endif
                                </div>

                                <p class="mt-3 max-w-copy text-app-body-sm text-ink-muted">{{ $log['details'] }}</p>

                                <dl class="mt-4 grid gap-x-6 gap-y-3 border-t border-divider pt-4 sm:grid-cols-3">
                                    <div>
                                        <dt class="text-app-body-sm text-ink-muted">Tenant ID</dt>
                                        <dd class="mt-0.5 break-all text-app-label text-ink">{{ $log['tenant_id'] }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-app-body-sm text-ink-muted">Owner</dt>
                                        <dd class="mt-0.5 break-words text-app-label text-ink">{{ $log['owner_name'] }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-app-body-sm text-ink-muted">Email</dt>
                                        <dd class="mt-0.5 break-all text-app-label text-ink">{{ $log['email'] }}</dd>
                                    </div>
                                </dl>
                            </article>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>
    </div>
</x-layouts.super-admin>

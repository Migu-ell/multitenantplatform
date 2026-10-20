<x-layouts.super-admin :fixed-viewport="true">
    @php
        $activeFilters = collect($filters)->only(['q', 'tenant_id', 'status', 'event_type', 'actor_role', 'outcome', 'date_from', 'date_to'])->filter(fn ($value) => filled($value))->count();
    @endphp
    <div class="mx-auto flex h-full min-h-0 w-full max-w-7xl flex-col gap-4">
        <section class="shrink-0 rounded-lg bg-slate-950 px-5 py-5 text-white shadow-sm sm:px-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-widest text-cyan-300">Tenant Monitoring</p>
                    <h1 class="mt-2 text-2xl font-semibold">Tenant Reports</h1>
                    <p class="mt-2 text-sm text-slate-300">Staff activity, sales, inventory changes, repairs, and workspace setup.</p>
                </div>
                <div class="flex items-center gap-3">
                    <a href="{{ route('admin.reports.index', $filters) }}" class="inline-flex h-11 w-11 items-center justify-center rounded-lg border border-white/20 text-white hover:bg-white/10" aria-label="Refresh report" title="Refresh report"><i class="fas fa-rotate-right" aria-hidden="true"></i></a>
                    <button type="button" x-data @click="$dispatch('open-modal', 'activity-filter')"
                            class="relative inline-flex h-11 w-11 items-center justify-center rounded-lg border border-white/20 bg-white/5 text-white hover:bg-white/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-cyan-300"
                            aria-label="Open activity filters" title="Filter reports">
                        <i class="fas fa-filter text-sm" aria-hidden="true"></i>
                        @if ($activeFilters)
                            <span class="absolute -right-1 -top-1 flex h-5 w-5 items-center justify-center rounded-full bg-emerald-600 text-xs font-semibold text-white">{{ $activeFilters }}</span>
                        @endif
                    </button>
                    <x-button href="{{ route('admin.reports.export', $filters) }}" variant="primary">
                        <i class="fas fa-file-export" aria-hidden="true"></i> Export CSV
                    </x-button>
                </div>
            </div>
        </section>

        <x-form-errors />
        <div class="grid shrink-0 grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach ([['Matching tenants', $totalTenants], ['Active accounts', $activeTenants], ['Inactive accounts', $inactiveTenants], ['Recorded events', $activityLogs->total()]] as [$label, $value])
                <div class="metric-card metric-card-compact">
                    <p class="metric-card-label">{{ $label }}</p>
                    <p class="metric-card-value">{{ number_format($value) }}</p>
                </div>
            @endforeach
        </div>

        <div class="grid min-h-0 flex-1 grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1fr)_280px]">
            <section class="workspace-panel flex min-h-0 flex-col overflow-hidden">
                <div class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-5 py-4">
                    <div>
                        <h2 id="tenant-activity-heading" class="workspace-panel-title">Tenant Activity</h2>
                        <p class="workspace-panel-description">{{ number_format($activityLogs->total()) }} matching events · Asia/Manila</p>
                    </div>
                    @if ($activeFilters)
                        <a href="{{ route('admin.reports.index') }}" class="btn-secondary">Clear filters</a>
                    @endif
                </div>
                <div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-600" role="region" aria-labelledby="tenant-activity-heading" tabindex="0">
                    @forelse ($activityLogs as $log)
                        <article class="rounded-lg border border-slate-200 p-4">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <h3 class="text-sm font-semibold text-slate-950">{{ $log['action'] }}</h3>
                                        <span class="rounded px-2 py-1 text-xs font-medium {{ $log['tone'] === 'danger' ? 'bg-red-50 text-red-800' : 'bg-slate-100 text-slate-700' }}">{{ $log['type_label'] }}</span>
                                    </div>
                                    <p class="mt-1 break-words text-sm font-medium text-slate-700">{{ $log['tenant_name'] }}</p>
                                    @if ($log['actor_name'])
                                        <p class="mt-1 text-xs text-slate-600">{{ $log['actor_name'] }} · {{ \Illuminate\Support\Str::headline($log['actor_role']) }} · {{ \Illuminate\Support\Str::headline($log['outcome']) }}</p>
                                    @endif
                                </div>
                                <time datetime="{{ $log['occurred_at']->toIso8601String() }}" class="shrink-0 text-xs text-slate-600">{{ $log['occurred_at']->format('M d, Y · g:i A') }}</time>
                            </div>
                            <p class="mt-3 text-sm leading-6 text-slate-600">{{ $log['details'] }}</p>
                            <details class="mt-3 border-t border-slate-100 pt-2">
                                <summary class="min-h-9 cursor-pointer py-2 text-sm font-semibold text-teal-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-600">{{ $log['actor_name'] ? 'Action and tenant details' : 'Tenant and run details' }}</summary>
                                <dl class="mt-3 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                                    @foreach (['Tenant ID' => $log['tenant_id'], 'Owner' => $log['owner_name'], 'Email' => $log['email'], 'Phone' => $log['phone_number'], 'Domains' => $log['domains'], 'Current account status' => ucfirst($log['status']), 'Requested status' => ucfirst($log['requested_status'] ?? '')] as $label => $value)
                                        <div class="min-w-0"><dt class="text-xs text-slate-500">{{ $label }}</dt><dd class="mt-1 break-words text-slate-900">{{ $value ?: 'Not recorded' }}</dd></div>
                                    @endforeach
                                    @if ($log['attempt_id'])
                                        <div class="min-w-0"><dt class="text-xs text-slate-500">Run reference</dt><dd class="mt-1 break-all text-xs text-slate-900">{{ $log['attempt_id'] }}</dd></div>
                                        <div><dt class="text-xs text-slate-500">Attempt / generation</dt><dd class="mt-1 text-slate-900">{{ $log['attempt_number'] ?? '—' }} / {{ $log['run_generation'] }}</dd></div>
                                    @endif
                                    @foreach ($log['activity_references'] as $type => $reference)
                                        <div><dt class="text-xs text-slate-500">{{ \Illuminate\Support\Str::headline($type) }} reference</dt><dd class="mt-1 break-all text-slate-900">{{ $reference }}</dd></div>
                                    @endforeach
                                    @if ($log['run_state'])
                                        <div><dt class="text-xs text-slate-500">Current run state</dt><dd class="mt-1 text-slate-900">{{ ucfirst($log['run_state']) }}</dd></div>
                                        <div><dt class="text-xs text-slate-500">Last recorded stage</dt><dd class="mt-1 text-slate-900">{{ $log['stage_label'] }}</dd></div>
                                        <div><dt class="text-xs text-slate-500">Workflow</dt><dd class="mt-1 text-slate-900">{{ $log['workflow_label'] }}</dd></div>
                                    @endif
                                    @if ($log['error_code'])
                                        <div><dt class="text-xs text-slate-500">Error code</dt><dd class="mt-1 break-words text-red-800">{{ $log['error_code'] }}</dd></div>
                                    @endif
                                </dl>
                                @foreach ($log['activity_records'] as $record)
                                    <div class="mt-4 border-t border-slate-100 pt-3">
                                        <p class="text-sm font-semibold text-slate-900">{{ \Illuminate\Support\Str::headline($record['type']) }} #{{ $record['id'] }} · {{ ucfirst($record['operation']) }}</p>
                                        <dl class="mt-2 grid gap-2 text-xs sm:grid-cols-2">
                                            @foreach ($record['fields'] as $field => $change)
                                                <div class="min-w-0"><dt class="text-slate-600">{{ \Illuminate\Support\Str::headline($field) }}</dt><dd class="mt-1 break-words font-medium text-slate-900">{{ is_bool($change['before']) ? ($change['before'] ? 'Yes' : 'No') : ($change['before'] ?? 'Not set') }} → {{ is_bool($change['after']) ? ($change['after'] ? 'Yes' : 'No') : ($change['after'] ?? 'Not set') }}</dd></div>
                                            @endforeach
                                        </dl>
                                    </div>
                                @endforeach
                                @if ($log['activity_record_count'] > count($log['activity_records']))
                                    <p class="mt-3 text-xs text-slate-600">{{ $log['activity_record_count'] }} affected records; showing the first {{ count($log['activity_records']) }}.</p>
                                @endif
                            </details>
                        </article>
                    @empty
                        <div class="rounded-lg border border-dashed border-slate-300 p-8 text-center">
                            <p class="text-sm font-semibold text-slate-900">No matching activity</p>
                            <p class="mt-2 text-sm text-slate-600">Adjust the tenant, dates, or activity filters.</p>
                        </div>
                    @endforelse
                </div>
                <div class="shrink-0 border-t border-slate-200 px-5 py-3">
                    <x-analytics-pagination :paginator="$activityLogs" label="Report pages" :show-controls="true" />
                </div>
            </section>
            <aside class="workspace-panel hidden min-h-0 flex-col overflow-y-auto p-5 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-600 xl:flex" aria-labelledby="report-summary-heading" tabindex="0">
                <h2 id="report-summary-heading" class="workspace-panel-title">Report Summary</h2>
                <p class="mt-1 text-xs leading-5 text-slate-600">Accounts with matching activity. Statuses reflect their current state.</p>
                <dl class="mt-4 space-y-3 text-sm">
                    @foreach (\App\Actions\Reports\BuildTenantActivityReport::STATUSES as $status)
                        <div class="flex justify-between gap-3 border-b border-slate-100 pb-3"><dt class="text-slate-600">{{ ucfirst($status) }}</dt><dd class="font-semibold tabular-nums text-slate-900">{{ number_format($statusCounts->get($status, 0)) }}</dd></div>
                    @endforeach
                </dl>
                <h3 class="mt-6 text-sm font-semibold text-slate-900">Events by Category</h3>
                <dl class="mt-4 space-y-3 text-sm">
                    @foreach (\App\Actions\Reports\BuildTenantActivityReport::TYPES as $type => $label)
                        <div class="flex justify-between gap-3"><dt class="text-slate-600">{{ $label }}</dt><dd class="font-semibold tabular-nums text-slate-900">{{ number_format($eventCounts->get($type, 0)) }}</dd></div>
                    @endforeach
                </dl>
            </aside>
        </div>
    </div>

    <x-modal name="activity-filter" maxWidth="lg" focusable>
        <form method="GET" action="{{ route('admin.reports.index') }}" class="p-6">
            <div class="flex items-start justify-between gap-4">
                <h2 class="text-xl font-semibold text-slate-950">Filter tenant reports</h2>
                <button type="button" x-data @click="$dispatch('close-modal', 'activity-filter')" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-slate-600 hover:bg-slate-100" aria-label="Close filter modal" title="Close filters"><i class="fas fa-times" aria-hidden="true"></i></button>
            </div>
            <div class="mt-5 grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-input-label for="report-search" value="Search activity" />
                    <x-text-input id="report-search" name="q" value="{{ $filters['q'] ?? '' }}" class="mt-1 block w-full" type="search" maxlength="150" placeholder="Tenant, staff member, activity, or reference" />
                </div>
                <div class="sm:col-span-2">
                    <x-input-label for="report-tenant" value="Tenant" />
                    <select id="report-tenant" name="tenant_id" class="form-control mt-1 min-h-11 w-full pr-10">
                        <option value="">All tenants</option>
                        @foreach ($tenantOptions as $tenant)<option value="{{ $tenant->id }}" @selected(($filters['tenant_id'] ?? '') === $tenant->id)>{{ $tenant->shop_name }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <x-input-label for="report-status" value="Current tenant status" />
                    <select id="report-status" name="status" class="form-control mt-1 min-h-11 w-full pr-10">
                        <option value="">All statuses</option>
                        @foreach (\App\Actions\Reports\BuildTenantActivityReport::STATUSES as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ ucfirst($status) }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <x-input-label for="report-type" value="Activity category" />
                    <select id="report-type" name="event_type" class="form-control mt-1 min-h-11 w-full pr-10">
                        <option value="">All categories</option>
                        @foreach (\App\Actions\Reports\BuildTenantActivityReport::TYPES as $type => $label)<option value="{{ $type }}" @selected(($filters['event_type'] ?? '') === $type)>{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div><x-input-label for="report-from" value="From (Asia/Manila)" /><input id="report-from" name="date_from" type="date" value="{{ $filters['date_from'] ?? '' }}" class="form-control mt-1 min-h-11 w-full"></div>
                <div><x-input-label for="report-to" value="To (Asia/Manila)" /><input id="report-to" name="date_to" type="date" value="{{ $filters['date_to'] ?? '' }}" class="form-control mt-1 min-h-11 w-full"></div>
                <div>
                    <x-input-label for="report-role" value="Staff role" />
                    <select id="report-role" name="actor_role" class="form-control mt-1 min-h-11 w-full pr-10"><option value="">All roles</option>@foreach (['shop_admin' => 'Shop Admin', 'cashier' => 'Cashier', 'technician' => 'Technician'] as $role => $label)<option value="{{ $role }}" @selected(($filters['actor_role'] ?? '') === $role)>{{ $label }}</option>@endforeach</select>
                </div>
                <div>
                    <x-input-label for="report-outcome" value="Action outcome" />
                    <select id="report-outcome" name="outcome" class="form-control mt-1 min-h-11 w-full pr-10"><option value="">All outcomes</option>@foreach (['completed' => 'Completed', 'failed' => 'Failed', 'validation_failed' => 'Validation failed'] as $outcome => $label)<option value="{{ $outcome }}" @selected(($filters['outcome'] ?? '') === $outcome)>{{ $label }}</option>@endforeach</select>
                </div>
                <div>
                    <x-input-label for="report-sort" value="Sort" />
                    <select id="report-sort" name="sort" class="form-control mt-1 min-h-11 w-full pr-10"><option value="newest" @selected(($filters['sort'] ?? 'newest') === 'newest')>Newest first</option><option value="oldest" @selected(($filters['sort'] ?? '') === 'oldest')>Oldest first</option></select>
                </div>
                <div>
                    <x-input-label for="report-page-size" value="Rows per page" />
                    <select id="report-page-size" name="per_page" class="form-control mt-1 min-h-11 w-full pr-10">@foreach ([10, 15, 25, 50] as $size)<option value="{{ $size }}" @selected((int) ($filters['per_page'] ?? 15) === $size)>{{ $size }}</option>@endforeach</select>
                </div>
            </div>
            <div class="mt-6 flex justify-end gap-3 border-t border-slate-200 pt-4">
                <a href="{{ route('admin.reports.index') }}" class="btn-secondary">Reset</a>
                <x-primary-button>Apply filters</x-primary-button>
            </div>
        </form>
    </x-modal>
</x-layouts.super-admin>

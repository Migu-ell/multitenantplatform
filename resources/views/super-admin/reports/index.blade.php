<x-layouts.super-admin :fixed-viewport="true" :mobile-reports="true">
    @php
        $activeFilters = collect($filters)->only(['q', 'status', 'event_type', 'actor_role', 'outcome', 'date_from', 'date_to'])->filter(fn ($value) => filled($value))->count();
        $advancedFilters = collect($filters)->only(['status', 'actor_role', 'outcome'])->filter(fn ($value) => filled($value))->count();
        $advancedOpen = $advancedFilters > 0 || ($filters['sort'] ?? 'newest') !== 'newest' || (int) ($filters['per_page'] ?? 15) !== 15;
    @endphp
    <div class="reports-page mx-auto flex h-full min-h-0 w-full max-w-7xl flex-col gap-4">
        <a href="{{ route('admin.reports.index') }}" class="inline-flex min-h-11 shrink-0 items-center gap-2 self-start rounded text-sm font-semibold text-teal-700 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700"><i class="fas fa-arrow-left" aria-hidden="true"></i> All tenants</a>
        <section class="reports-hero shrink-0 rounded-lg bg-slate-950 px-5 py-5 text-white shadow-sm sm:px-6">
            <div class="reports-hero-content flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="workspace-mobile-redundant text-xs font-semibold uppercase tracking-widest text-cyan-300">Tenant Monitoring</p>
                    <h1 class="reports-hero-title mt-2 break-words text-2xl font-semibold">{{ $selectedTenant->shop_name }}</h1>
                    <p class="reports-hero-meta mt-2 text-sm text-slate-300">{{ $selectedTenant->owner_name }} · {{ $selectedTenant->trashed() ? 'Deleted tenant' : ucfirst($selectedTenant->status) }}</p>
                </div>
                <div class="reports-actions flex items-center gap-3">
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
                    <a href="{{ route('admin.reports.index', $filters) }}" class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-white/20 text-white hover:bg-white/10" aria-label="Refresh report" title="Refresh report"><x-lucide name="refresh-cw" class="h-4 w-4" aria-hidden="true" /></a>
                </div>
            </div>
        </section>

        <x-form-errors />
        <x-active-filters :clear-url="route('admin.reports.index', ['tenant_id' => $selectedTenant->id])" :fields="['q' => 'Search', 'event_type' => 'Category', 'status' => 'Tenant status', 'actor_role' => 'Role', 'outcome' => 'Outcome', 'date_from' => 'From', 'date_to' => 'To', 'sort' => 'Sort']" />
        <div class="reports-metrics grid shrink-0 grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach ([['Activities', $activityLogs->total()], ['Completed actions', $outcomeCounts->get('completed', 0)], ['Queued requests', $outcomeCounts->get('queued', 0)], ['Needs attention', $outcomeCounts->get('failed', 0) + $outcomeCounts->get('validation_failed', 0)]] as [$label, $value])
                <div class="metric-card metric-card-compact">
                    <p class="metric-card-label">{{ $label }}</p>
                    <p class="metric-card-value">{{ number_format($value) }}</p>
                </div>
            @endforeach
        </div>

        <div class="reports-content grid min-h-0 flex-1 grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1fr)_280px]">
            <section class="reports-panel workspace-panel flex min-h-0 flex-col overflow-hidden">
                <div class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-5 py-4">
                    <div>
                        <h2 id="tenant-activity-heading" class="workspace-panel-title">Activities</h2>
                        <p class="workspace-panel-description">{{ number_format($activityLogs->total()) }} matching events · Asia/Manila</p>
                    </div>
                </div>
                <div class="reports-feed min-h-0 flex-1 space-y-3 overflow-y-auto p-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-600" role="region" aria-labelledby="tenant-activity-heading" tabindex="0">
                    @forelse ($activityLogs as $log)
                        <article class="reports-activity rounded-lg border border-slate-200 p-4">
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
                            <p class="text-sm font-semibold text-slate-900">No matching activities</p>
                            <p class="mt-2 text-sm text-slate-600">No activities match these dates and filters.</p>
                        </div>
                    @endforelse
                </div>
                <div class="shrink-0 border-t border-slate-200 px-5 py-3">
                    <x-analytics-pagination :paginator="$activityLogs" label="Report pages" :show-controls="true" />
                </div>
            </section>
            <aside class="workspace-panel hidden min-h-0 flex-col overflow-y-auto p-5 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-600 xl:flex" aria-labelledby="report-summary-heading" tabindex="0">
                <h2 id="report-summary-heading" class="workspace-panel-title">Report Summary</h2>
                <p class="mt-1 break-words text-sm text-slate-600">{{ $selectedTenant->shop_name }}</p>
                <h3 class="mt-6 text-sm font-semibold text-slate-900">Events by Category</h3>
                <dl class="mt-4 space-y-3 text-sm">
                    @foreach (\App\Actions\Reports\BuildTenantActivityReport::TYPES as $type => $label)
                        @if ($eventCounts->get($type, 0) > 0)
                        <div class="flex justify-between gap-3"><dt class="text-slate-600">{{ $label }}</dt><dd class="font-semibold tabular-nums text-slate-900">{{ number_format($eventCounts->get($type, 0)) }}</dd></div>
                        @endif
                    @endforeach
                </dl>
            </aside>
        </div>
    </div>

    <x-modal name="activity-filter" maxWidth="lg" labelledby="report-filter-title" class="reports-filter-modal" focusable>
        <form method="GET" action="{{ route('admin.reports.index') }}" class="reports-filter-form p-6">
            <input type="hidden" name="tenant_id" value="{{ $selectedTenant->id }}">
            <div class="flex items-start justify-between gap-4">
                <h2 id="report-filter-title" class="text-xl font-semibold text-slate-950">Filter tenant reports</h2>
                <button type="button" x-data @click="$dispatch('close-modal', 'activity-filter')" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-slate-600 hover:bg-slate-100" aria-label="Close filter modal" title="Close filters"><i class="fas fa-times" aria-hidden="true"></i></button>
            </div>
            <div class="mt-5 grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-input-label for="report-search" value="Search activity" />
                    <x-text-input id="report-search" name="q" value="{{ $filters['q'] ?? '' }}" class="mt-1 block w-full" type="search" maxlength="150" placeholder="Search activity, staff or reference" />
                </div>
                <div class="sm:col-span-2">
                    <x-input-label for="report-type" value="Activity category" />
                    <select id="report-type" name="event_type" class="form-control mt-1 min-h-11 w-full pr-10">
                        <option value="">All categories</option>
                        @foreach (\App\Actions\Reports\BuildTenantActivityReport::TYPES as $type => $label)<option value="{{ $type }}" @selected(($filters['event_type'] ?? '') === $type)>{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div><x-input-label for="report-from" value="From" /><input id="report-from" name="date_from" type="date" value="{{ $filters['date_from'] ?? '' }}" class="form-control mt-1 min-h-11 w-full" aria-describedby="report-dates-help"></div>
                <div><x-input-label for="report-to" value="To" /><input id="report-to" name="date_to" type="date" value="{{ $filters['date_to'] ?? '' }}" class="form-control mt-1 min-h-11 w-full" aria-describedby="report-dates-help"></div>
                <p id="report-dates-help" class="text-xs text-slate-600 sm:col-span-2">Dates use Philippine time (Asia/Manila).</p>
            </div>
            <details id="report-advanced-filters" class="mt-5 border-t border-slate-200 pt-2" @if ($advancedOpen) open @endif>
                <summary class="cursor-pointer rounded py-3 text-sm font-semibold text-teal-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">More options @if ($advancedFilters) ({{ $advancedFilters }} applied) @endif</summary>
                <div class="mt-2 grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-input-label for="report-status" value="Tenant status" />
                    <select id="report-status" name="status" class="form-control mt-1 min-h-11 w-full pr-10">
                        <option value="">All statuses</option>
                        @foreach (\App\Actions\Reports\BuildTenantActivityReport::STATUSES as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ ucfirst($status) }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <x-input-label for="report-role" value="Staff role" />
                    <select id="report-role" name="actor_role" class="form-control mt-1 min-h-11 w-full pr-10"><option value="">All roles</option>@foreach (['shop_admin' => 'Shop Admin', 'cashier' => 'Cashier', 'technician' => 'Technician', 'inventory_clerk' => 'Inventory Clerk'] as $role => $label)<option value="{{ $role }}" @selected(($filters['actor_role'] ?? '') === $role)>{{ $label }}</option>@endforeach</select>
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
            </details>
            <div class="reports-filter-actions mt-6 flex justify-end gap-3 border-t border-slate-200 pt-4">
                <a href="{{ route('admin.reports.index', ['tenant_id' => $selectedTenant->id]) }}" class="btn-secondary">Reset</a>
                <x-primary-button>Apply filters</x-primary-button>
            </div>
        </form>
    </x-modal>
</x-layouts.super-admin>

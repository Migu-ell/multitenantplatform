<x-layouts.app>
    <div class="page-shell">
        @php
            $isTechnician = auth()->user()->role === 'technician';
        @endphp
        <!-- Page Header -->
        <div class="mb-6">
            <x-page-summary-hero page="repairs" :eyebrow="$isTechnician ? 'Technician Repairs' : 'Shop Repairs'" title="Repair Jobs"
                                 description="Check repair status and open a job to update it." :stats="$pageSummary">
                <x-slot:actions>
                    @if (! $isTechnician)
                        <x-button href="{{ route('app.repair-jobs.create') }}" variant="primary">
                            <i class="fas fa-plus"></i> New Job
                        </x-button>
                    @endif
                </x-slot:actions>
            </x-page-summary-hero>
        </div>

        <form method="GET" action="{{ route('app.repair-jobs.index') }}" x-data class="mb-4 flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white p-4">
            @if ($status)<input type="hidden" name="status" value="{{ $status }}">@endif
            <div>
                <label for="sort" class="mb-1 block text-sm font-medium text-slate-700">Sort</label>
                <select id="sort" name="sort" x-on:change="$el.form.requestSubmit()" class="min-h-11 w-full min-w-48 rounded-lg border border-slate-300 bg-white pl-3 pr-10 text-sm focus:ring-2 focus:ring-emerald-600">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="name_asc" @selected($sort === 'name_asc')>Customer A–Z</option>
                    <option value="name_desc" @selected($sort === 'name_desc')>Customer Z–A</option>
                    <option value="device_asc" @selected($sort === 'device_asc')>Device A–Z</option>
                    <option value="device_desc" @selected($sort === 'device_desc')>Device Z–A</option>
                </select>
            </div>
            <div>
                <label for="per_page" class="mb-1 block text-sm font-medium text-slate-700">Rows per page</label>
                <select id="per_page" name="per_page" x-on:change="$el.form.requestSubmit()" class="min-h-11 min-w-24 rounded-lg border border-slate-300 bg-white pl-3 pr-10 text-sm focus:ring-2 focus:ring-emerald-600">
                    @foreach ([10, 15, 25, 50] as $size)<option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>@endforeach
                </select>
            </div>
            <button type="submit" class="btn-secondary min-h-11">Apply filters</button>
        </form>

        <x-active-filters :clear-url="route('app.repair-jobs.index')" />
        <!-- Status Filter -->
        <div class="mb-6 flex flex-wrap gap-2 rounded-2xl border border-slate-700 bg-white p-2 shadow-sm">
            <a href="{{ route('app.repair-jobs.index', request()->except('status', 'page')) }}"
               class="px-3 py-2 rounded-xl text-sm font-semibold {{ !request('status') ? 'bg-green-700 text-white' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
                All
            </a>
            <a href="{{ route('app.repair-jobs.index', array_merge(request()->except('status', 'page'), ['status' => 'pending'])) }}"
               class="px-3 py-2 rounded-xl text-sm font-semibold {{ request('status') === 'pending' ? 'bg-amber-700 text-white' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
                Pending
            </a>
            <a href="{{ route('app.repair-jobs.index', array_merge(request()->except('status', 'page'), ['status' => 'in_progress'])) }}"
               class="px-3 py-2 rounded-xl text-sm font-semibold {{ request('status') === 'in_progress' ? 'bg-green-700 text-white' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
                In Progress
            </a>
            <a href="{{ route('app.repair-jobs.index', array_merge(request()->except('status', 'page'), ['status' => 'released'])) }}"
               class="px-3 py-2 rounded-xl text-sm font-semibold {{ request('status') === 'released' ? 'bg-violet-700 text-white' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
                For release
            </a>
            <a href="{{ route('app.repair-jobs.index', array_merge(request()->except('status', 'page'), ['status' => 'completed'])) }}"
               class="px-3 py-2 rounded-xl text-sm font-semibold {{ request('status') === 'completed' ? 'bg-emerald-700 text-white' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}">
                Completed
            </a>
        </div>

        <!-- Jobs Table -->
        <x-card>
            <div class="overflow-x-auto">
                <table class="table-soft w-full">
                    <thead>
                        <tr>
                            <th>Job ID</th>
                            <th>Customer</th>
                            <th>Device</th>
                            <th>Description</th>
                            <th>Status</th>
                            <th>Date</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($repairJobs as $job)
                            <tr>
                                <td class="font-mono text-xs text-slate-900">{{ $job->id }}</td>
                                <td class="text-slate-900">
                                    <span class="font-medium">{{ $job->customer?->name ?? 'N/A' }}</span>
                                    @if ($job->customer?->contact_number)<a class="block text-xs text-emerald-700 underline" href="tel:{{ $job->customer->contact_number }}">{{ $job->customer->contact_number }}</a>@endif
                                    @if ($job->customer?->email)<a class="block text-xs text-emerald-700 underline" href="mailto:{{ $job->customer->email }}">{{ $job->customer->email }}</a>@endif
                                </td>
                                <td class="text-slate-600">{{ $job->device }}</td>
                                <td class="text-xs text-slate-600">{{ Str::limit($job->issue_description ?? '', 40) }}</td>
                                <td>
                                    <x-badge status="{{ $job->status }}">
                                        {{ $job->status === 'released' ? 'For release' : ucfirst(str_replace('_', ' ', $job->status)) }}
                                    </x-badge>
                                </td>
                                <td class="text-slate-600">{{ $job->created_at->format('M d, Y') }}</td>
                                <td>
                                    <div class="flex items-center gap-2">
                                        <a href="{{ route($job->status === 'completed' ? 'app.repair-jobs.show' : 'app.repair-jobs.edit', $job->id) }}"
                                           class="text-teal-700 hover:text-teal-900 text-sm font-medium">
                                            {{ $job->status === 'completed' ? 'View details' : 'Update' }}
                                        </a>
                                        @if (! $isTechnician && $job->status !== 'completed')
                                            <form action="{{ route('app.repair-jobs.destroy', $job->id) }}"
                                                  method="POST" class="inline"
                                                  data-confirm-title="Delete repair job?"
                                                  data-confirm-message="This repair job will be permanently deleted.">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="action-link-danger">
                                                    Delete
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="py-8 text-center text-slate-600">
                                    {{ request('status') ? 'No repair jobs with this status.' : 'No repair jobs yet.' }}
                                    @if (! $isTechnician)
                                        <a href="{{ route('app.repair-jobs.create') }}" class="text-teal-700 hover:underline">Create one</a>
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>

        <!-- Pagination -->
        @if ($repairJobs->hasPages())
            <div class="mt-6">
                <x-analytics-pagination :paginator="$repairJobs" label="Repair job pages" />
            </div>
        @endif
    </div>
</x-layouts.app>

<x-layouts.app>
    <div class="max-w-7xl mx-auto space-y-8">
        <x-page-summary-hero page="dashboard" eyebrow="Technician Dashboard" title="My Repair Jobs"
                             description="Review assigned repairs and update their status." :stats="$pageSummary" />

        <section class="space-y-4">
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <div class="metric-card">
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <p class="metric-card-label">Assigned Jobs</p>
                            <p class="metric-card-value">{{ $technicianAssignedRepairs ?? 0 }}</p>
                        </div>
                        <div class="metric-card-icon bg-cyan-100 text-[#0F172A]">
                            <i class="fas fa-clipboard-list"></i>
                        </div>
                    </div>
                </div>

                <div class="metric-card">
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <p class="metric-card-label">In Progress</p>
                            <p class="metric-card-value">{{ $technicianInProgressRepairs ?? 0 }}</p>
                        </div>
                        <div class="metric-card-icon bg-blue-100 text-blue-800">
                            <i class="fas fa-tools"></i>
                        </div>
                    </div>
                </div>

                <div class="metric-card">
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <p class="metric-card-label">For release</p>
                            <p class="metric-card-value">{{ $technicianReadyPickupRepairs ?? 0 }}</p>
                        </div>
                        <div class="metric-card-icon bg-cyan-100 text-[#0F172A]">
                            <i class="fas fa-shipping-fast"></i>
                        </div>
                    </div>
                </div>

                <div class="metric-card">
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <p class="metric-card-label">Completed</p>
                            <p class="metric-card-value">{{ $technicianCompletedRepairs ?? 0 }}</p>
                        </div>
                        <div class="metric-card-icon bg-green-100 text-green-800">
                            <i class="fas fa-check-circle"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="workspace-panel p-5">
                <div class="flex items-center justify-between gap-4 pb-4 border-b border-slate-200">
                    <div>
                        <h2 class="workspace-panel-title">Jobs by Status</h2>
                        <p class="workspace-mobile-redundant workspace-panel-description">Your assigned jobs by status.</p>
                    </div>
                    <span class="rounded-xl bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-700 ring-1 ring-teal-100">{{ array_sum($repairStatusCounts) ?? 0 }} total</span>
                </div>

                @php
                    $statusTotal = array_sum($repairStatusCounts) ?: 1;
                @endphp
                <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    @foreach (['pending' => 'Pending', 'in_progress' => 'In progress', 'released' => 'For release', 'completed' => 'Completed'] as $statusKey => $label)
                        @php
                            $count = $repairStatusCounts[$statusKey] ?? 0;
                            $percent = round(($count / $statusTotal) * 100);
                        @endphp
                        <div>
                            <div class="flex items-center justify-between text-sm text-slate-500">
                                <span>{{ $label }}</span>
                                <span>{{ $count }} job{{ $count === 1 ? '' : 's' }}</span>
                            </div>
                            <div class="mt-2 h-3 overflow-hidden rounded-xl bg-slate-100">
                                <div class="h-full rounded-xl bg-teal-500" style="width: {{ $percent }}%;"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1.35fr)_minmax(0,0.65fr)]">
            <div class="min-w-0 rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between pb-4 border-b border-slate-200">
                    <div>
                        <h2 class="text-xl font-semibold text-slate-900">Assigned Repair Jobs</h2>
                        <p class="workspace-mobile-redundant mt-1 text-sm text-slate-500">Open jobs assigned to you.</p>
                    </div>
                    <a href="{{ route('app.repair-jobs.index') }}" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition hover:border-cyan-200 hover:bg-cyan-50 hover:text-cyan-800">
                        View all repair jobs
                        <i class="fas fa-arrow-right text-xs"></i>
                    </a>
                </div>

                <div class="mt-6 overflow-x-auto" tabindex="0" role="region" aria-label="Assigned repair jobs table">
                    <table class="w-full min-w-[44rem] text-left text-sm text-slate-600">
                        <thead class="bg-slate-50 text-slate-900">
                            <tr>
                                <th class="px-4 py-3 font-semibold">Job #</th>
                                <th class="px-4 py-3 font-semibold">Customer</th>
                                <th class="px-4 py-3 font-semibold">Device</th>
                                <th class="px-4 py-3 font-semibold">Issue</th>
                                <th class="px-4 py-3 font-semibold">Received</th>
                                <th class="px-4 py-3 font-semibold">Status</th>
                                <th class="px-4 py-3 font-semibold">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            @forelse ($assignedRepairJobs as $job)
                                <tr class="hover:bg-slate-50">
                                    <td class="px-4 py-4 font-mono text-xs text-slate-900">#{{ $job->id }}</td>
                                    <td class="px-4 py-4 text-slate-900">{{ $job->customer?->name ?? 'Walk-in' }}</td>
                                    <td class="px-4 py-4 text-slate-600">{{ $job->device }}</td>
                                    <td class="px-4 py-4 text-slate-600 text-xs">{{ Str::limit($job->issue_description ?? 'No issue details', 40) }}</td>
                                    <td class="px-4 py-4 text-slate-600">{{ $job->created_at->format('M d') }}</td>
                                    <td class="px-4 py-4">
                                        <x-badge status="{{ $job->status }}">{{ $job->status === 'released' ? 'For release' : ucfirst(str_replace('_', ' ', $job->status)) }}</x-badge>
                                    </td>
                                    <td class="px-4 py-4">
                                        <div class="flex flex-wrap gap-2">
                                            <a href="{{ route($job->status === 'completed' ? 'app.repair-jobs.show' : 'app.repair-jobs.edit', $job->id) }}" class="inline-flex min-h-11 items-center rounded-xl bg-green-700 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-green-800">{{ $job->status === 'completed' ? 'View details' : 'Update' }}</a>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-4 py-8 text-center text-slate-500">No assigned repair jobs yet. Check back when new work is assigned to you.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="min-w-0 space-y-6">
                <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
                    <div class="flex items-center justify-between gap-4 pb-4 border-b border-slate-200">
                        <div>
                            <h2 class="text-lg font-semibold text-slate-900">Recently updated jobs</h2>
                            <p class="mt-1 text-sm text-slate-500">Latest saved status for each assigned job.</p>
                        </div>
                        <span class="rounded-xl bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-700 ring-1 ring-teal-100">{{ $activityLog->count() }} jobs</span>
                    </div>
                    <div class="mt-6 space-y-4">
                        @forelse ($activityLog as $entry)
                            <div class="rounded-2xl bg-slate-50 p-4">
                                <div class="flex items-start justify-between gap-3">
                                    <div>
                                        <p class="text-sm font-semibold text-slate-900">Job #{{ $entry['job_id'] }} · {{ $entry['device'] }}</p>
                                        <p class="mt-1 text-xs text-slate-500">{{ $entry['updated_at'] }}</p>
                                    </div>
                                    <span class="rounded-xl bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-800 ring-1 ring-teal-100">{{ $entry['status_label'] }}</span>
                                </div>
                                <p class="mt-3 text-sm text-slate-600">{{ $entry['note'] }}</p>
                            </div>
                        @empty
                            <div class="rounded-2xl bg-slate-50 p-5 text-sm text-slate-500">No assigned jobs yet.</div>
                        @endforelse
                    </div>
                </div>

                <div class="rounded-2xl bg-slate-950 p-6 text-slate-100 shadow-sm ring-1 ring-slate-800">
                    <h2 class="text-lg font-semibold text-white">Workshop reminder</h2>
                    <p class="mt-2 text-sm text-slate-300">Update the job to For release when the device is ready for pickup. The shop admin completes the job after the customer collects it.</p>
                </div>
            </div>
        </section>
    </div>
</x-layouts.app>

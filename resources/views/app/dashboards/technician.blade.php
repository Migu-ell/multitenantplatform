<x-layouts.app>
    <div class="max-w-7xl mx-auto space-y-8">
        <section class="rounded-2xl app-hero-surface px-6 py-8 shadow-sm ring-1 ring-white/10 text-white">
            <div class="grid gap-6 lg:grid-cols-[1.5fr_0.95fr] lg:items-center">
                <div class="space-y-4">
                    <p class="text-xs uppercase tracking-[0.18em] text-cyan-300">Technician Dashboard</p>
                    <h1 class="text-3xl font-semibold tracking-tight">Repair Workspace</h1>
                    <p class="max-w-2xl text-slate-200/90 text-sm sm:text-base">Review your assigned jobs, update progress, and keep repair handoffs clear.</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="rounded-2xl bg-white/[0.06] p-5 shadow-sm ring-1 ring-white/10 backdrop-blur">
                        <p class="text-sm uppercase tracking-[0.14em] text-cyan-300">New Assignments</p>
                        <p class="mt-4 text-3xl font-semibold">{{ $newAssignmentsCount ?? 0 }}</p>
                        <p class="mt-2 text-sm text-slate-300">Assigned in the last 24 hours</p>
                    </div>
                    <div class="rounded-2xl bg-white/[0.06] p-5 shadow-sm ring-1 ring-white/10 backdrop-blur">
                        <p class="text-sm uppercase tracking-[0.14em] text-cyan-300">Technician</p>
                        <p class="mt-4 text-3xl font-semibold">{{ auth()->user()->name }}</p>
                        <p class="mt-2 text-sm text-slate-300">Assigned repair queue</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="grid gap-6 xl:grid-cols-[1.25fr_0.75fr]">
            <div class="grid gap-6 md:grid-cols-2 xl:grid-cols-2">
                <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <p class="text-sm font-semibold uppercase tracking-[0.14em] text-slate-500">Assigned Jobs</p>
                            <p class="mt-4 text-3xl font-semibold text-slate-900">{{ $technicianAssignedRepairs ?? 0 }}</p>
                        </div>
                        <div class="inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-cyan-100 text-[#0F172A] shadow-sm">
                            <i class="fas fa-clipboard-list text-lg"></i>
                        </div>
                    </div>
                </div>

                <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <p class="text-sm font-semibold uppercase tracking-[0.14em] text-slate-500">In Progress</p>
                            <p class="mt-4 text-3xl font-semibold text-slate-900">{{ $technicianInProgressRepairs ?? 0 }}</p>
                        </div>
                        <div class="inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-blue-100 text-blue-800 shadow-sm">
                            <i class="fas fa-tools text-lg"></i>
                        </div>
                    </div>
                </div>

                <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <p class="text-sm font-semibold uppercase tracking-[0.14em] text-slate-500">Ready for Pickup</p>
                            <p class="mt-4 text-3xl font-semibold text-slate-900">{{ $technicianReadyPickupRepairs ?? 0 }}</p>
                        </div>
                        <div class="inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-cyan-100 text-[#0F172A] shadow-sm">
                            <i class="fas fa-shipping-fast text-lg"></i>
                        </div>
                    </div>
                </div>

                <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <p class="text-sm font-semibold uppercase tracking-[0.14em] text-slate-500">Completed</p>
                            <p class="mt-4 text-3xl font-semibold text-slate-900">{{ $technicianCompletedRepairs ?? 0 }}</p>
                        </div>
                        <div class="inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-green-100 text-green-800 shadow-sm">
                            <i class="fas fa-check-circle text-lg"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
                <div class="flex items-center justify-between gap-4 pb-4 border-b border-slate-200">
                    <div>
                        <h2 class="text-lg font-semibold text-slate-900">Jobs by Status</h2>
                        <p class="mt-1 text-sm text-slate-500">Status distribution for your assigned queue.</p>
                    </div>
                    <span class="rounded-xl bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-700 ring-1 ring-teal-100">{{ array_sum($repairStatusCounts) ?? 0 }} total</span>
                </div>

                @php
                    $statusTotal = array_sum($repairStatusCounts) ?: 1;
                @endphp
                <div class="mt-6 space-y-4">
                    @foreach (['pending' => 'Received', 'in_progress' => 'Under Repair', 'released' => 'Ready for Pickup', 'completed' => 'Completed'] as $statusKey => $label)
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
                                <div class="h-full rounded-xl bg-teal-500" style="width: {{ max(4, $percent) }}%;"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="grid gap-6 xl:grid-cols-[1.35fr_0.65fr]">
            <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between pb-4 border-b border-slate-200">
                    <div>
                        <h2 class="text-xl font-semibold text-slate-900">Assigned Repair Jobs</h2>
                        <p class="mt-1 text-sm text-slate-500">Open jobs assigned to you, ready for updates.</p>
                    </div>
                    <a href="{{ route('app.repair-jobs.index') }}" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition hover:border-cyan-200 hover:bg-cyan-50 hover:text-cyan-800">
                        View full queue
                        <i class="fas fa-arrow-right text-xs"></i>
                    </a>
                </div>

                <div class="mt-6 overflow-x-auto">
                    <table class="min-w-full text-left text-sm text-slate-600">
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
                                        <x-badge status="{{ $job->status }}">{{ ucfirst(str_replace('_', ' ', $job->status)) }}</x-badge>
                                    </td>
                                    <td class="px-4 py-4">
                                        <div class="flex flex-wrap gap-2">
                                            <a href="{{ route('app.repair-jobs.edit', $job->id) }}" class="inline-flex items-center rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 transition hover:border-slate-300 hover:bg-slate-50">View</a>
                                            <a href="{{ route('app.repair-jobs.edit', $job->id) }}" class="inline-flex items-center rounded-xl bg-green-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-green-700">Update</a>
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

            <div class="space-y-6">
                <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200/80">
                    <div class="flex items-center justify-between gap-4 pb-4 border-b border-slate-200">
                        <div>
                            <h2 class="text-lg font-semibold text-slate-900">Recent Activity</h2>
                            <p class="mt-1 text-sm text-slate-500">Latest job updates you made.</p>
                        </div>
                        <span class="rounded-xl bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-700 ring-1 ring-teal-100">{{ $activityLog->count() }} entries</span>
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
                            <div class="rounded-2xl bg-slate-50 p-5 text-sm text-slate-500">No recent activity yet. Updates will appear here once you change job statuses.</div>
                        @endforelse
                    </div>
                </div>

                <div class="rounded-2xl bg-slate-950 p-6 text-slate-100 shadow-sm ring-1 ring-slate-800">
                    <div class="flex items-center justify-between gap-4 pb-4 border-b border-slate-800">
                        <div>
                            <h2 class="text-lg font-semibold text-white">Notifications</h2>
                            <p class="mt-1 text-sm text-slate-400">Status confirmations and admin alerts.</p>
                        </div>
                        <span class="rounded-xl bg-teal-500/15 px-3 py-1 text-xs font-semibold text-cyan-200">Live update</span>
                    </div>

                    <div class="mt-6 space-y-4 text-sm text-slate-200">
                        <div class="rounded-2xl bg-slate-950/90 p-4">
                            <div class="flex items-center justify-between gap-3">
                                <div>
                                    <p class="font-semibold text-white">Auto-notify admin</p>
                                    <p class="mt-1 text-slate-400">When you mark a job completed, the shop admin receives a notification.</p>
                                </div>
                                <span class="rounded-xl bg-teal-500/10 px-3 py-1 text-xs font-semibold text-cyan-200">Enabled</span>
                            </div>
                        </div>

                        <div class="rounded-2xl bg-slate-950/90 p-4">
                            <div class="flex items-center justify-between gap-3">
                                <div>
                                    <p class="font-semibold text-white">New repair job assigned</p>
                                    <p class="mt-1 text-slate-400">{{ $newAssignmentsCount ?? 0 }} jobs assigned in the last 24 hours.</p>
                                </div>
                                <i class="fas fa-bell text-cyan-300"></i>
                            </div>
                        </div>

                        <div class="rounded-2xl bg-slate-950/90 p-4 text-slate-400">
                            <p class="font-semibold text-white">Workshop reminder</p>
                            <p class="mt-1">Keep customer contact details handy and update status after each repair milestone.</p>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</x-layouts.app>

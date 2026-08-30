@php
    $statusLabels = [
        'pending' => 'Pending',
        'in_progress' => 'In progress',
        'completed' => 'Completed',
        'released' => 'Released',
    ];
@endphp

<x-layouts.app title="Technician dashboard">
    <div class="page-shell">
        <header class="flex flex-col gap-4 border-b border-divider pb-5 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="page-heading">Technician dashboard</h1>
                <p class="page-subheading">
                    Review assigned repairs and record clear progress for {{ auth()->user()->name }}.
                </p>
            </div>
            <x-button href="{{ route('app.repair-jobs.index') }}" variant="secondary">
                View repair queue
                <x-lucide name="arrow-right" class="h-5 w-5" />
            </x-button>
        </header>

        <section class="surface-panel overflow-hidden" aria-labelledby="repair-summary-heading">
            <div class="border-b border-divider px-4 py-4 sm:px-5">
                <h2 id="repair-summary-heading" class="section-heading">Assigned repair summary</h2>
                <p class="section-description">Current totals for your assigned queue.</p>
            </div>
            <dl class="grid grid-cols-2 divide-x divide-y divide-divider sm:grid-cols-4 sm:divide-y-0">
                @foreach ($statusLabels as $status => $label)
                    <div class="min-w-0 px-4 py-4 sm:px-5">
                        <dt class="text-app-body-sm text-ink-muted">{{ $label }}</dt>
                        <dd class="mt-1 text-app-headline tabular-data text-ink">
                            {{ $repairStatusCounts[$status] ?? 0 }}
                        </dd>
                    </div>
                @endforeach
            </dl>
        </section>

        <section aria-labelledby="assigned-repairs-heading">
            <div class="mb-4 flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h2 id="assigned-repairs-heading" class="section-heading">Assigned repairs</h2>
                    <p class="section-description">Open a repair to update its literal status or technician notes.</p>
                </div>
                <p class="text-app-body-sm text-ink-muted">
                    Showing {{ $assignedRepairJobs->count() }} recent assignment{{ $assignedRepairJobs->count() === 1 ? '' : 's' }}
                </p>
            </div>

            @if ($assignedRepairJobs->isEmpty())
                <div class="empty-state">
                    <h3 class="empty-state-title">No assigned repairs</h3>
                    <p class="empty-state-copy">Repairs assigned to your account will appear here.</p>
                </div>
            @else
                <div class="grid gap-4 lg:grid-cols-2">
                    @foreach ($assignedRepairJobs as $job)
                        <article class="surface-panel overflow-hidden" aria-labelledby="dashboard-repair-{{ $job->id }}">
                            <div class="flex items-start justify-between gap-3 border-b border-divider px-4 py-4 sm:px-5">
                                <div class="min-w-0">
                                    <h3 id="dashboard-repair-{{ $job->id }}" class="text-app-title text-ink">
                                        Repair #{{ $job->id }}
                                    </h3>
                                    <p class="mt-1 tabular-data text-app-body-sm text-ink-muted">
                                        {{ $job->created_at->format('M j, Y') }}
                                    </p>
                                </div>
                                <x-badge :status="$job->status">
                                    {{ $statusLabels[$job->status] ?? \Illuminate\Support\Str::headline((string) $job->status) }}
                                </x-badge>
                            </div>

                            <dl class="divide-y divide-divider px-4 sm:px-5">
                                <div class="grid gap-1 py-3 sm:grid-cols-[7rem_minmax(0,1fr)] sm:gap-4">
                                    <dt class="text-app-label text-ink-muted">Customer</dt>
                                    <dd class="break-words text-app-body-sm text-ink">{{ $job->customer?->name ?? 'Walk-in customer' }}</dd>
                                </div>
                                <div class="grid gap-1 py-3 sm:grid-cols-[7rem_minmax(0,1fr)] sm:gap-4">
                                    <dt class="text-app-label text-ink-muted">Device</dt>
                                    <dd class="break-words text-app-body-sm text-ink">{{ $job->device }}</dd>
                                </div>
                                <div class="grid gap-1 py-3 sm:grid-cols-[7rem_minmax(0,1fr)] sm:gap-4">
                                    <dt class="text-app-label text-ink-muted">Issue</dt>
                                    <dd class="break-words text-app-body-sm text-ink">
                                        {{ $job->issue_description ?: 'No issue description recorded.' }}
                                    </dd>
                                </div>
                                <div class="grid gap-1 py-3 sm:grid-cols-[7rem_minmax(0,1fr)] sm:gap-4">
                                    <dt class="text-app-label text-ink-muted">Notes</dt>
                                    <dd class="break-words text-app-body-sm text-ink">
                                        {{ $job->technician_notes ?: 'No technician notes yet.' }}
                                    </dd>
                                </div>
                            </dl>

                            <div class="border-t border-divider bg-surface-subtle p-3">
                                <a
                                    href="{{ route('app.repair-jobs.edit', $job->id) }}"
                                    class="btn-primary w-full"
                                >
                                    Update repair
                                </a>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>
    </div>
</x-layouts.app>

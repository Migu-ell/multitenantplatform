@php
    $isTechnician = auth()->user()->role === 'technician';
    $statusLabels = [
        'pending' => 'Pending',
        'in_progress' => 'In progress',
        'completed' => 'Completed',
        'released' => 'Released',
    ];
    $activeStatus = (string) request('status', '');
@endphp

<x-layouts.app :title="$isTechnician ? 'My repair jobs' : 'Repair jobs'">
    <div class="page-shell">
        <header class="flex flex-col gap-4 border-b border-divider pb-5 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="page-heading">{{ $isTechnician ? 'My repair jobs' : 'Repair jobs' }}</h1>
                <p class="page-subheading">
                    {{ $isTechnician
                        ? 'Review and update repairs assigned to your account.'
                        : 'Create, review, update, and permanently delete shop repair records.' }}
                </p>
            </div>
            @unless ($isTechnician)
                <x-button href="{{ route('app.repair-jobs.create') }}">
                    New repair
                </x-button>
            @endunless
        </header>

        <nav class="flex flex-wrap gap-2" aria-label="Filter repair jobs by status">
            <a
                href="{{ route('app.repair-jobs.index') }}"
                class="{{ $activeStatus === '' ? 'btn-primary' : 'btn-secondary' }}"
                @if ($activeStatus === '') aria-current="page" @endif
            >
                All
            </a>
            @foreach ($statusLabels as $status => $label)
                <a
                    href="{{ route('app.repair-jobs.index', ['status' => $status]) }}"
                    class="{{ $activeStatus === $status ? 'btn-primary' : 'btn-secondary' }}"
                    @if ($activeStatus === $status) aria-current="page" @endif
                >
                    {{ $label }}
                </a>
            @endforeach
        </nav>

        @if ($repairJobs->isEmpty())
            <section class="empty-state" aria-labelledby="repair-empty-heading">
                <h2 id="repair-empty-heading" class="empty-state-title">
                    {{ $activeStatus === '' ? 'No repair jobs found' : 'No matching repair jobs' }}
                </h2>
                <p class="empty-state-copy">
                    @if ($activeStatus !== '')
                        Choose another status or show all repair jobs.
                    @elseif ($isTechnician)
                        Repairs assigned to your account will appear here.
                    @else
                        Create the first repair record for the shop.
                    @endif
                </p>
                <div class="mt-5 flex flex-wrap justify-center gap-2">
                    @if ($activeStatus !== '')
                        <a href="{{ route('app.repair-jobs.index') }}" class="btn-secondary">Show all repairs</a>
                    @endif
                    @unless ($isTechnician)
                        <a href="{{ route('app.repair-jobs.create') }}" class="btn-primary">Create repair</a>
                    @endunless
                </div>
            </section>
        @else
            <section
                @class([
                    'grid gap-4 md:grid-cols-2' => $isTechnician,
                    'space-y-3 lg:hidden' => ! $isTechnician,
                ])
                aria-label="{{ $isTechnician ? 'Assigned repair jobs' : 'Repair jobs' }}"
            >
                @foreach ($repairJobs as $job)
                    <article class="surface-panel overflow-hidden" aria-labelledby="repair-card-{{ $job->id }}">
                        <div class="flex items-start justify-between gap-3 border-b border-divider px-4 py-4">
                            <div class="min-w-0">
                                <h2 id="repair-card-{{ $job->id }}" class="text-app-title text-ink">
                                    Repair #{{ $job->id }}
                                </h2>
                                <p class="mt-1 tabular-data text-app-body-sm text-ink-muted">
                                    {{ $job->created_at->format('M j, Y') }}
                                </p>
                            </div>
                            <x-badge :status="$job->status">
                                {{ $statusLabels[$job->status] ?? \Illuminate\Support\Str::headline((string) $job->status) }}
                            </x-badge>
                        </div>

                        <dl class="divide-y divide-divider px-4">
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
                            @if ($isTechnician)
                                <div class="grid gap-1 py-3 sm:grid-cols-[7rem_minmax(0,1fr)] sm:gap-4">
                                    <dt class="text-app-label text-ink-muted">Notes</dt>
                                    <dd class="break-words text-app-body-sm text-ink">
                                        {{ $job->technician_notes ?: 'No technician notes yet.' }}
                                    </dd>
                                </div>
                            @endif
                        </dl>

                        <div class="flex flex-col gap-2 border-t border-divider bg-surface-subtle p-3 sm:flex-row">
                            @if ($isTechnician)
                                <a href="{{ route('app.repair-jobs.edit', $job->id) }}" class="btn-primary w-full">
                                    Update repair
                                </a>
                            @else
                                <a href="{{ route('app.repair-jobs.edit', $job->id) }}" class="btn-secondary flex-1">
                                    Edit repair
                                </a>
                                <button
                                    type="button"
                                    class="action-link-danger flex-1"
                                    x-on:click="$dispatch('open-modal', 'permanent-delete-repair-{{ $job->id }}')"
                                >
                                    Delete permanently
                                </button>
                            @endif
                        </div>
                    </article>
                @endforeach
            </section>

            @unless ($isTechnician)
                <section class="table-region hidden lg:block" aria-label="Repair jobs">
                    <table class="table-soft min-w-[960px]">
                        <thead>
                            <tr>
                                <th scope="col">Job ID</th>
                                <th scope="col">Customer</th>
                                <th scope="col">Device</th>
                                <th scope="col">Issue</th>
                                <th scope="col">Status</th>
                                <th scope="col">Date created</th>
                                <th scope="col">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($repairJobs as $job)
                                <tr>
                                    <td class="whitespace-nowrap font-semibold">#{{ $job->id }}</td>
                                    <td class="max-w-44 break-words">{{ $job->customer?->name ?? 'Walk-in customer' }}</td>
                                    <td class="max-w-44 break-words">{{ $job->device }}</td>
                                    <td class="max-w-64 break-words">
                                        {{ \Illuminate\Support\Str::limit($job->issue_description ?: 'No issue description recorded.', 70) }}
                                    </td>
                                    <td>
                                        <x-badge :status="$job->status">
                                            {{ $statusLabels[$job->status] ?? \Illuminate\Support\Str::headline((string) $job->status) }}
                                        </x-badge>
                                    </td>
                                    <td class="whitespace-nowrap tabular-data">{{ $job->created_at->format('M j, Y') }}</td>
                                    <td>
                                        <div class="flex flex-wrap gap-1">
                                            <a href="{{ route('app.repair-jobs.edit', $job->id) }}" class="action-link">
                                                Edit
                                            </a>
                                            <button
                                                type="button"
                                                class="action-link-danger"
                                                x-on:click="$dispatch('open-modal', 'permanent-delete-repair-{{ $job->id }}')"
                                            >
                                                Delete permanently
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </section>
            @endunless
        @endif

        @if ($repairJobs->hasPages())
            <nav aria-label="Repair job list pages">
                {{ $repairJobs->links() }}
            </nav>
        @endif
    </div>

    @unless ($isTechnician)
        @foreach ($repairJobs as $job)
            <x-modal
                name="permanent-delete-repair-{{ $job->id }}"
                maxWidth="md"
                labelledby="permanent-delete-repair-title-{{ $job->id }}"
                :close-on-backdrop="false"
            >
                <div class="p-5 sm:p-6">
                    <div class="pr-10">
                        <h2 id="permanent-delete-repair-title-{{ $job->id }}" class="section-heading">
                            Permanently delete repair #{{ $job->id }}?
                        </h2>
                        <p class="section-description">This action cannot be undone.</p>
                    </div>

                    <div class="alert alert-danger mt-5">
                        <p>
                            The repair record for <strong>{{ $job->device }}</strong>, including its status and technician notes, will be permanently removed.
                        </p>
                    </div>

                    <div class="mt-6 flex flex-col-reverse gap-2 border-t border-divider pt-4 sm:flex-row sm:justify-end">
                        <button
                            type="button"
                            class="btn-secondary"
                            x-on:click="$dispatch('close-modal', 'permanent-delete-repair-{{ $job->id }}')"
                        >
                            Cancel
                        </button>
                        <form action="{{ route('app.repair-jobs.destroy', $job->id) }}" method="POST">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn-danger w-full" data-modal-primary>
                                Delete permanently
                            </button>
                        </form>
                    </div>
                </div>
            </x-modal>
        @endforeach
    @endunless
</x-layouts.app>

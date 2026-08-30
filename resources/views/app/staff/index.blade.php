<x-layouts.app title="Staff">
    <div class="page-shell">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h1 class="page-heading">Staff</h1>
                <p class="page-subheading">Manage cashier and technician accounts, access status, and workload summaries.</p>
            </div>

            <x-button href="{{ route('app.staff.create') }}" variant="primary" class="w-full shrink-0 sm:w-auto">
                Add staff member
            </x-button>
        </header>

        <section aria-labelledby="cashiers-heading">
            <div class="mb-3 flex items-end justify-between gap-4">
                <div>
                    <h2 id="cashiers-heading" class="section-heading">Cashiers</h2>
                    <p class="section-description">Accounts that can use the point of sale and review permitted sales.</p>
                </div>
                <p class="shrink-0 text-app-body-sm text-ink-muted">
                    {{ $cashiers->count() }} {{ \Illuminate\Support\Str::plural('account', $cashiers->count()) }}
                </p>
            </div>

            <div class="grid gap-4 lg:grid-cols-2">
                @forelse ($cashiers as $member)
                    @php
                        $stats = $salesStats->get($member->id);
                        $totalSales = (int) ($stats->total_sales ?? 0);
                        $totalAmount = (float) ($stats->total_amount ?? 0);
                        $deactivateModalName = 'deactivate-staff-'.$member->id;
                        $deactivateTitleId = 'deactivate-staff-title-'.$member->id;
                    @endphp

                    <article class="rounded-surface border border-divider bg-surface">
                        <div class="flex min-w-0 items-start justify-between gap-4 p-4 sm:p-5">
                            <div class="min-w-0">
                                <h3 class="text-app-title break-words text-ink">{{ $member->name }}</h3>
                                <p class="mt-1 break-all text-app-body-sm text-ink-muted">{{ $member->email }}</p>
                            </div>
                            <x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}" class="shrink-0">
                                {{ $member->is_active ? 'Active' : 'Inactive' }}
                            </x-badge>
                        </div>

                        <dl class="grid grid-cols-2 border-y border-divider bg-surface-subtle">
                            <div class="min-w-0 px-4 py-3 sm:px-5">
                                <dt class="text-app-body-sm text-ink-muted">Processed sales</dt>
                                <dd class="mt-1 text-app-title tabular-nums text-ink">{{ number_format($totalSales) }}</dd>
                            </div>
                            <div class="min-w-0 border-l border-divider px-4 py-3 sm:px-5">
                                <dt class="text-app-body-sm text-ink-muted">Sales value</dt>
                                <dd class="mt-1 text-app-title tabular-nums text-ink">₱{{ number_format($totalAmount, 2) }}</dd>
                            </div>
                        </dl>

                        <div class="flex flex-wrap items-center gap-2 p-3 sm:px-4">
                            <x-button
                                href="{{ route('app.staff.edit', $member->id) }}"
                                variant="secondary"
                                size="sm"
                                aria-label="Edit account for {{ $member->name }}"
                            >
                                Edit account
                            </x-button>

                            @if ($member->is_active)
                                <x-button
                                    type="button"
                                    variant="danger"
                                    size="sm"
                                    x-data
                                    x-on:click="$dispatch('open-modal', @js($deactivateModalName))"
                                    aria-haspopup="dialog"
                                    aria-controls="modal-{{ $deactivateModalName }}"
                                >
                                    Deactivate
                                </x-button>
                            @else
                                <p class="inline-flex min-h-control items-center px-2 text-app-body-sm font-medium text-ink-muted">
                                    Sign-in disabled
                                </p>
                            @endif
                        </div>
                    </article>

                    @if ($member->is_active)
                        <x-modal
                            :name="$deactivateModalName"
                            max-width="md"
                            :show-close="false"
                            :labelledby="$deactivateTitleId"
                        >
                            <div class="p-5 sm:p-6">
                                <h2 id="{{ $deactivateTitleId }}" class="text-app-headline text-ink">
                                    Deactivate {{ $member->name }}?
                                </h2>
                                <p class="mt-3 text-app-body text-ink-muted">
                                    {{ $member->name }} will no longer be able to sign in. Existing sales records will be kept, and this account will not be deleted.
                                </p>

                                <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                                    <x-button
                                        type="button"
                                        variant="secondary"
                                        class="w-full sm:w-auto"
                                        x-on:click="$dispatch('close-modal', @js($deactivateModalName))"
                                    >
                                        Keep active
                                    </x-button>

                                    <form action="{{ route('app.staff.destroy', $member->id) }}" method="POST">
                                        @csrf
                                        @method('DELETE')
                                        <x-button type="submit" variant="danger" class="w-full sm:w-auto" data-modal-primary>
                                            Deactivate account
                                        </x-button>
                                    </form>
                                </div>
                            </div>
                        </x-modal>
                    @endif
                @empty
                    <div class="empty-state lg:col-span-2">
                        <h3 class="empty-state-title">No cashier accounts</h3>
                        <p class="empty-state-copy">Add a cashier when someone needs access to the point of sale.</p>
                    </div>
                @endforelse
            </div>
        </section>

        <section aria-labelledby="technicians-heading">
            <div class="mb-3 flex items-end justify-between gap-4">
                <div>
                    <h2 id="technicians-heading" class="section-heading">Technicians</h2>
                    <p class="section-description">Accounts that can review and update their assigned repair jobs.</p>
                </div>
                <p class="shrink-0 text-app-body-sm text-ink-muted">
                    {{ $technicians->count() }} {{ \Illuminate\Support\Str::plural('account', $technicians->count()) }}
                </p>
            </div>

            <div class="grid gap-4 lg:grid-cols-2">
                @forelse ($technicians as $member)
                    @php
                        $stats = $repairStats->get($member->id);
                        $inProgress = (int) ($stats->in_progress ?? 0);
                        $repaired = (int) ($stats->repaired ?? 0);
                        $deactivateModalName = 'deactivate-staff-'.$member->id;
                        $deactivateTitleId = 'deactivate-staff-title-'.$member->id;
                    @endphp

                    <article class="rounded-surface border border-divider bg-surface">
                        <div class="flex min-w-0 items-start justify-between gap-4 p-4 sm:p-5">
                            <div class="min-w-0">
                                <h3 class="text-app-title break-words text-ink">{{ $member->name }}</h3>
                                <p class="mt-1 break-all text-app-body-sm text-ink-muted">{{ $member->email }}</p>
                            </div>
                            <x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}" class="shrink-0">
                                {{ $member->is_active ? 'Active' : 'Inactive' }}
                            </x-badge>
                        </div>

                        <dl class="grid grid-cols-2 border-y border-divider bg-surface-subtle">
                            <div class="min-w-0 px-4 py-3 sm:px-5">
                                <dt class="text-app-body-sm text-ink-muted">In progress</dt>
                                <dd class="mt-1 text-app-title tabular-nums text-ink">{{ number_format($inProgress) }}</dd>
                            </div>
                            <div class="min-w-0 border-l border-divider px-4 py-3 sm:px-5">
                                <dt class="text-app-body-sm text-ink-muted">Completed or released</dt>
                                <dd class="mt-1 text-app-title tabular-nums text-ink">{{ number_format($repaired) }}</dd>
                            </div>
                        </dl>

                        <div class="flex flex-wrap items-center gap-2 p-3 sm:px-4">
                            <x-button
                                href="{{ route('app.staff.edit', $member->id) }}"
                                variant="secondary"
                                size="sm"
                                aria-label="Edit account for {{ $member->name }}"
                            >
                                Edit account
                            </x-button>

                            @if ($member->is_active)
                                <x-button
                                    type="button"
                                    variant="danger"
                                    size="sm"
                                    x-data
                                    x-on:click="$dispatch('open-modal', @js($deactivateModalName))"
                                    aria-haspopup="dialog"
                                    aria-controls="modal-{{ $deactivateModalName }}"
                                >
                                    Deactivate
                                </x-button>
                            @else
                                <p class="inline-flex min-h-control items-center px-2 text-app-body-sm font-medium text-ink-muted">
                                    Sign-in disabled
                                </p>
                            @endif
                        </div>
                    </article>

                    @if ($member->is_active)
                        <x-modal
                            :name="$deactivateModalName"
                            max-width="md"
                            :show-close="false"
                            :labelledby="$deactivateTitleId"
                        >
                            <div class="p-5 sm:p-6">
                                <h2 id="{{ $deactivateTitleId }}" class="text-app-headline text-ink">
                                    Deactivate {{ $member->name }}?
                                </h2>
                                <p class="mt-3 text-app-body text-ink-muted">
                                    {{ $member->name }} will no longer be able to sign in. Existing repair records will be kept, and this account will not be deleted.
                                </p>

                                <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                                    <x-button
                                        type="button"
                                        variant="secondary"
                                        class="w-full sm:w-auto"
                                        x-on:click="$dispatch('close-modal', @js($deactivateModalName))"
                                    >
                                        Keep active
                                    </x-button>

                                    <form action="{{ route('app.staff.destroy', $member->id) }}" method="POST">
                                        @csrf
                                        @method('DELETE')
                                        <x-button type="submit" variant="danger" class="w-full sm:w-auto" data-modal-primary>
                                            Deactivate account
                                        </x-button>
                                    </form>
                                </div>
                            </div>
                        </x-modal>
                    @endif
                @empty
                    <div class="empty-state lg:col-span-2">
                        <h3 class="empty-state-title">No technician accounts</h3>
                        <p class="empty-state-copy">Add a technician when someone needs access to assigned repair work.</p>
                    </div>
                @endforelse
            </div>
        </section>
    </div>
</x-layouts.app>

@php
    $isTechnician = $isTechnician ?? false;
    $statusLabels = [
        'pending' => 'Pending',
        'in_progress' => 'In progress',
        'completed' => 'Completed',
        'released' => 'Released',
    ];
@endphp

<x-layouts.app title="Update repair">
    <div class="page-shell max-w-4xl">
        <header class="border-b border-divider pb-5">
            <a href="{{ route('app.repair-jobs.index') }}" class="btn-ghost -ml-3">
                <x-lucide name="arrow-right" class="h-5 w-5 rotate-180" />
                Back to repair jobs
            </a>
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <h1 class="page-heading">Update repair #{{ $repairJob->id }}</h1>
                <x-badge :status="$repairJob->status">
                    {{ $statusLabels[$repairJob->status] ?? \Illuminate\Support\Str::headline((string) $repairJob->status) }}
                </x-badge>
            </div>
            <p class="page-subheading">
                {{ $isTechnician
                    ? 'Update the literal repair status and record technician notes.'
                    : 'Update the repair assignment, details, status, and estimate.' }}
            </p>
        </header>

        <x-card>
            <x-form-errors />

            <form action="{{ route('app.repair-jobs.update', $repairJob->id) }}" method="POST">
                @csrf
                @method('PUT')

                @if ($isTechnician)
                    <section class="mb-6 overflow-hidden rounded-surface border border-divider" aria-labelledby="repair-details-heading">
                        <div class="border-b border-divider bg-surface-subtle px-4 py-3">
                            <h2 id="repair-details-heading" class="text-app-title text-ink">Repair details</h2>
                            <p class="mt-1 text-app-body-sm text-ink-muted">These details are read only for technicians.</p>
                        </div>
                        <dl class="divide-y divide-divider px-4">
                            <div class="grid gap-1 py-3 sm:grid-cols-[8rem_minmax(0,1fr)] sm:gap-4">
                                <dt class="text-app-label text-ink-muted">Customer</dt>
                                <dd class="break-words text-app-body-sm text-ink">
                                    {{ $repairJob->customer?->name ?? 'Walk-in customer' }}
                                </dd>
                            </div>
                            <div class="grid gap-1 py-3 sm:grid-cols-[8rem_minmax(0,1fr)] sm:gap-4">
                                <dt class="text-app-label text-ink-muted">Device</dt>
                                <dd class="break-words text-app-body-sm text-ink">{{ $repairJob->device }}</dd>
                            </div>
                            <div class="grid gap-1 py-3 sm:grid-cols-[8rem_minmax(0,1fr)] sm:gap-4">
                                <dt class="text-app-label text-ink-muted">Issue</dt>
                                <dd class="break-words text-app-body-sm text-ink">
                                    {{ $repairJob->issue_description ?: 'No issue description recorded.' }}
                                </dd>
                            </div>
                        </dl>
                    </section>

                    <x-select
                        label="Status"
                        name="status"
                        :options="$statusLabels"
                        :value="$repairJob->status"
                        required
                    />

                    <div class="field-group mb-4">
                        <label for="technician_notes" class="form-label">Technician notes</label>
                        <p id="technician_notes-help" class="form-help">
                            Record work performed, findings, or the next repair step.
                        </p>
                        <textarea
                            id="technician_notes"
                            name="technician_notes"
                            rows="5"
                            class="form-control w-full resize-y placeholder:text-ink-muted"
                            placeholder="Add repair progress or findings."
                            aria-describedby="technician_notes-help{{ $errors->has('technician_notes') ? ' technician_notes-error' : '' }}"
                            @if ($errors->has('technician_notes')) aria-invalid="true" @endif
                        >{{ old('technician_notes', $repairJob->technician_notes) }}</textarea>
                        @if ($errors->has('technician_notes'))
                            <p id="technician_notes-error" class="form-error" aria-live="polite">
                                {{ $errors->first('technician_notes') }}
                            </p>
                        @endif
                    </div>
                @else
                    <x-select
                        label="Customer"
                        name="customer_id"
                        :options="$customers->pluck('name', 'id')"
                        placeholder="Walk-in customer (optional)"
                        :value="$repairJob->customer_id"
                        helper="Leave blank when the customer does not have a saved profile."
                    />

                    <x-select
                        label="Technician"
                        name="technician_id"
                        :options="$technicians->pluck('name', 'id')"
                        placeholder="Select a technician"
                        :value="$repairJob->technician_id"
                        required
                    />

                    <x-input
                        label="Device"
                        name="device"
                        :value="$repairJob->device"
                        placeholder="Example: iPhone 14 or Samsung TV"
                        maxlength="150"
                        required
                    />

                    <div class="field-group mb-4">
                        <label for="issue_description" class="form-label">Issue description</label>
                        <textarea
                            id="issue_description"
                            name="issue_description"
                            rows="5"
                            class="form-control w-full resize-y placeholder:text-ink-muted"
                            placeholder="Describe the reported issue and visible damage."
                            @if ($errors->has('issue_description')) aria-invalid="true" aria-describedby="issue_description-error" @endif
                        >{{ old('issue_description', $repairJob->issue_description) }}</textarea>
                        @if ($errors->has('issue_description'))
                            <p id="issue_description-error" class="form-error" aria-live="polite">
                                {{ $errors->first('issue_description') }}
                            </p>
                        @endif
                    </div>

                    <x-select
                        label="Status"
                        name="status"
                        :options="$statusLabels"
                        :value="$repairJob->status"
                        required
                    />

                    <x-input
                        label="Estimated cost (₱)"
                        name="estimated_cost"
                        type="number"
                        inputmode="decimal"
                        min="0"
                        step="0.01"
                        :value="$repairJob->estimated_cost"
                        placeholder="0.00"
                        helper="Optional. Enter zero or a positive amount."
                    />
                @endif

                <div class="mt-6 flex flex-col-reverse gap-2 border-t border-divider pt-4 sm:flex-row sm:justify-end">
                    <x-button href="{{ route('app.repair-jobs.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                    <x-button type="submit">
                        Update repair
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

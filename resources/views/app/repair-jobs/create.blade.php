<x-layouts.app title="Create repair">
    <div class="page-shell max-w-4xl">
        <header class="border-b border-divider pb-5">
            <a href="{{ route('app.repair-jobs.index') }}" class="btn-ghost -ml-3">
                <x-lucide name="arrow-right" class="h-5 w-5 rotate-180" />
                Back to repair jobs
            </a>
            <h1 class="page-heading mt-3">Create repair</h1>
            <p class="page-subheading">Record the customer, assigned technician, device, issue, status, and estimate.</p>
        </header>

        <x-card>
            <x-form-errors />

            <form action="{{ route('app.repair-jobs.store') }}" method="POST">
                @csrf

                <x-select
                    label="Customer"
                    name="customer_id"
                    :options="$customers->pluck('name', 'id')"
                    placeholder="Walk-in customer (optional)"
                    helper="Leave blank when the customer does not have a saved profile."
                />

                <x-select
                    label="Technician"
                    name="technician_id"
                    :options="$technicians->pluck('name', 'id')"
                    placeholder="Select a technician"
                    :value="$defaultTechnicianId"
                    required
                />

                <x-input
                    label="Device"
                    name="device"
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
                    >{{ old('issue_description') }}</textarea>
                    @if ($errors->has('issue_description'))
                        <p id="issue_description-error" class="form-error" aria-live="polite">
                            {{ $errors->first('issue_description') }}
                        </p>
                    @endif
                </div>

                <x-select
                    label="Status"
                    name="status"
                    :options="[
                        'pending' => 'Pending',
                        'in_progress' => 'In progress',
                        'completed' => 'Completed',
                        'released' => 'Released',
                    ]"
                    value="pending"
                    required
                />

                <x-input
                    label="Estimated cost (₱)"
                    name="estimated_cost"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    step="0.01"
                    placeholder="0.00"
                    helper="Optional. Enter zero or a positive amount."
                />

                <div class="mt-6 flex flex-col-reverse gap-2 border-t border-divider pt-4 sm:flex-row sm:justify-end">
                    <x-button href="{{ route('app.repair-jobs.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                    <x-button type="submit">
                        Create repair
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

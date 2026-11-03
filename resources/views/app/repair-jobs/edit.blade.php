<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.repair-jobs.index') }}" class="mb-4 inline-flex min-h-11 items-center gap-2 text-sm font-medium text-teal-700 hover:text-teal-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">
                <i class="fas fa-arrow-left"></i> Back to Repair Jobs
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Update Repair Job: {{ $repairJob->customer?->name ?? 'N/A' }}</h1>
            <p class="mt-2 text-sm text-slate-600">Pending → In progress → For release (ready for pickup) → Completed (customer collected).</p>
        </div>

        @if ($repairJob->customer)
            <div class="mb-6 rounded-xl border border-slate-200 bg-white p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-base font-semibold text-slate-950">Customer contact</h2>
                    @if (! ($isTechnician ?? false))
                        <a href="{{ route('app.repair-jobs.customer-contact.edit', [$repairJob, $repairJob->customer]) }}" class="inline-flex min-h-11 items-center text-sm font-medium text-teal-700 underline underline-offset-2 hover:text-teal-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">Edit customer contact</a>
                    @endif
                </div>
                <p class="mt-2 font-medium text-slate-900">{{ $repairJob->customer->name }}</p>
                <div class="mt-2 flex flex-wrap gap-x-6 gap-y-2 text-sm text-slate-700">
                    @if ($repairJob->customer->contact_number)<a class="text-emerald-700 underline" href="tel:{{ $repairJob->customer->contact_number }}">{{ $repairJob->customer->contact_number }}</a>@endif
                    @if ($repairJob->customer->email)<a class="text-emerald-700 underline" href="mailto:{{ $repairJob->customer->email }}">{{ $repairJob->customer->email }}</a>@endif
                    @if ($repairJob->customer->address)<span>{{ $repairJob->customer->address }}</span>@endif
                </div>
            </div>
        @endif

        <!-- Edit Form -->
        <x-card>
            <x-form-errors />
            @php
                $isTechnician = $isTechnician ?? false;
                $statusLabels = ['pending' => 'Pending', 'in_progress' => 'In Progress', 'released' => 'For release', 'completed' => 'Completed'];
                $nextStatus = ['pending' => 'in_progress', 'in_progress' => 'released', 'released' => 'completed'][$repairJob->status] ?? null;
                $statusOptions = [$repairJob->status => $statusLabels[$repairJob->status]];
                if ($nextStatus && ! ($isTechnician && $nextStatus === 'completed')) {
                    $statusOptions[$nextStatus] = $statusLabels[$nextStatus];
                }
            @endphp

            <form action="{{ route('app.repair-jobs.update', $repairJob->id) }}" method="POST" class="space-y-6"
                  x-data="{ status: {{ Illuminate\Support\Js::from(old('status', $repairJob->status)) }} }"
                  x-bind:data-confirm-title="status === 'completed' ? 'Complete repair job?' : null"
                  x-bind:data-confirm-message="status === 'completed' ? 'Confirm customer collected device. This finalizes and locks repair.' : null">
                @csrf
                @method('PUT')

                @if ($isTechnician)
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div>
                            <p class="text-xs text-gray-500">Customer</p>
                            <p class="text-sm font-medium text-gray-900">{{ $repairJob->customer?->name ?? 'N/A' }}</p>
                        </div>
                        <div>
                            <p class="text-xs text-gray-500">Device</p>
                            <p class="text-sm font-medium text-gray-900">{{ $repairJob->device }}</p>
                        </div>
                    </div>

                    <div>
                        <p class="text-xs text-gray-500">Reported issue</p>
                        <p class="text-sm text-gray-900">{{ $repairJob->issue_description ?: 'No issue recorded' }}</p>
                    </div>

                    <x-select
                        label="Status"
                        name="status"
                        :options="$statusOptions"
                        value="{{ $repairJob->status }}"
                        x-model="status"
                        required
                    />

                    <div>
                        <label for="technician_notes" class="block text-sm font-medium text-gray-700 mb-1">
                            Current technician notes
                        </label>
                        <textarea id="technician_notes" name="technician_notes" rows="4" aria-describedby="technician-notes-help" placeholder="Describe the current repair findings and work..."
                                  class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-green-500">{{ old('technician_notes', $repairJob->technician_notes) }}</textarea>
                        <p id="technician-notes-help" class="mt-2 text-sm text-slate-600">These are the saved notes for this job, not a history of each status change. Changing status keeps this text unless you edit it.</p>
                        @if ($errors->has('technician_notes'))
                            <p class="text-red-700 text-sm mt-1">{{ $errors->first('technician_notes') }}</p>
                        @endif
                    </div>
                @else
                    <x-select
                        label="Customer"
                        name="customer_id"
                        :options="$customers->pluck('name', 'id')"
                        placeholder="Select customer"
                        value="{{ $repairJob->customer_id }}"
                    />

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <x-input
                            label="Device"
                            name="device"
                            value="{{ $repairJob->device }}"
                            placeholder="e.g., iPhone 14, Samsung TV"
                            required
                        />

                        <x-select
                            label="Technician"
                            name="technician_id"
                            :options="$technicians->pluck('name', 'id')"
                            placeholder="Assign technician"
                            value="{{ $repairJob->technician_id }}"
                        />
                    </div>

                    <div>
                        <label for="issue_description" class="block text-sm font-medium text-gray-700 mb-1">
                            Reported issue
                        </label>
                        <textarea id="issue_description" name="issue_description" rows="4" placeholder="Describe the issue and damage..."
                                  class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-green-500">{{ $repairJob->issue_description }}</textarea>
                        @if ($errors->has('issue_description'))
                            <p class="text-red-500 text-sm mt-1">{{ $errors->first('issue_description') }}</p>
                        @endif
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <x-select
                            label="Status"
                            name="status"
                            :options="$statusOptions"
                            value="{{ $repairJob->status }}"
                            x-model="status"
                            required
                        />

                        <x-input
                            label="Estimated Cost (₱)"
                            name="estimated_cost"
                            type="number"
                            step="0.01"
                            value="{{ $repairJob->estimated_cost }}"
                            placeholder="0.00"
                        />
                    </div>
                    <div>
                        <h2 class="text-sm font-medium text-slate-700">Current technician notes</h2>
                        <p class="mt-2 whitespace-pre-wrap text-sm text-slate-900">{{ $repairJob->technician_notes ?: 'No notes recorded.' }}</p>
                        <p class="mt-2 text-sm text-slate-600">These saved notes stay the same when you change status. They are not a progress history.</p>
                    </div>
                @endif

                <div class="pt-4 flex justify-end gap-3">
                    <x-button href="{{ route('app.repair-jobs.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary">
                        <i class="fas fa-save"></i> Save repair job
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.repair-jobs.index') }}" class="text-green-600 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Repair Jobs
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Edit Repair Job: {{ $repairJob->customer?->name ?? 'N/A' }}</h1>
        </div>

        @if ($repairJob->customer)
            <div class="mb-6 rounded-xl border border-slate-200 bg-white p-5">
                <h2 class="text-base font-semibold text-slate-950">Customer contact</h2>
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
            @endphp

            <form action="{{ route('app.repair-jobs.update', $repairJob->id) }}" method="POST" class="space-y-6"
                  x-data="{ status: {{ Illuminate\Support\Js::from(old('status', $repairJob->status)) }} }"
                  x-bind:data-confirm-title="status === 'released' && status !== '{{ $repairJob->status }}' ? 'Release repair job?' : (status === 'completed' && status !== '{{ $repairJob->status }}' ? 'Complete repair job?' : null)"
                  x-bind:data-confirm-message="status === 'released' && status !== '{{ $repairJob->status }}' ? 'Confirm the device has been returned to the customer.' : (status === 'completed' && status !== '{{ $repairJob->status }}' ? 'Confirm this repair is complete.' : null)">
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
                        :options="['pending' => 'Pending', 'in_progress' => 'In Progress', 'completed' => 'Completed', 'released' => 'Released']"
                        value="{{ $repairJob->status }}"
                        x-model="status"
                        required
                    />

                    <div>
                        <label for="technician_notes" class="block text-sm font-medium text-gray-700 mb-1">
                            Technician notes
                        </label>
                        <textarea id="technician_notes" name="technician_notes" rows="4" placeholder="Add notes or progress updates..."
                                  class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-green-500">{{ old('technician_notes', $repairJob->technician_notes) }}</textarea>
                        @if ($errors->has('technician_notes'))
                            <p class="text-red-500 text-sm mt-1">{{ $errors->first('technician_notes') }}</p>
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
                            :options="['pending' => 'Pending', 'in_progress' => 'In Progress', 'completed' => 'Completed', 'released' => 'Released']"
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

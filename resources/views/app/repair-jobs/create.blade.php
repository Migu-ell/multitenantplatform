<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.repair-jobs.index') }}" class="inline-flex min-h-11 items-center text-teal-700 hover:text-teal-900 text-sm font-medium mb-4">
                <i class="fas fa-arrow-left"></i> Back to Repair Jobs
            </a>
            <h1 class="text-3xl font-bold text-gray-900">New repair job</h1>
        </div>

        <!-- Create Form -->
        <x-card>
            <x-form-errors />

            <form action="{{ route('app.repair-jobs.store') }}" method="POST" class="space-y-6"
                  x-data="{ customerMode: '{{ old('customer_id') ? 'existing' : 'new' }}', status: {{ Illuminate\Support\Js::from(old('status', 'pending')) }} }"
                  x-bind:data-confirm-title="status === 'released' ? 'Record released repair?' : (status === 'completed' ? 'Record completed repair?' : null)"
                  data-confirm-message="Check the customer, device and repair status before finalizing.">
                @csrf

                <fieldset class="rounded-xl border border-slate-200 p-5">
                    <legend class="px-2 text-base font-semibold text-slate-950">Customer contact</legend>
                    <p class="mb-4 text-sm text-slate-600">Keep a way to reach the customer when the repair is ready.</p>
                    <div class="mb-5 flex flex-wrap gap-4 text-sm font-medium text-slate-800">
                        <label class="inline-flex min-h-11 cursor-pointer items-center gap-2"><input type="radio" x-model="customerMode" value="new" class="text-emerald-700 focus:ring-emerald-600"> New walk-in customer</label>
                        <label class="inline-flex min-h-11 cursor-pointer items-center gap-2"><input type="radio" x-model="customerMode" value="existing" class="text-emerald-700 focus:ring-emerald-600"> Existing customer</label>
                    </div>
                    <div x-show="customerMode === 'existing'" x-cloak>
                        <x-select label="Existing customer" name="customer_id" :options="$customers->pluck('name', 'id')" placeholder="Choose a customer" x-bind:disabled="customerMode !== 'existing'" x-bind:required="customerMode === 'existing'" />
                    </div>
                    <fieldset x-show="customerMode === 'new'" x-bind:disabled="customerMode !== 'new'" x-cloak class="grid gap-1 md:grid-cols-2">
                        <x-input label="Customer name" name="new_customer_name" placeholder="Full name" x-bind:required="customerMode === 'new'" />
                        <x-input label="Mobile number" name="new_customer_contact_number" type="tel" inputmode="numeric" maxlength="11" pattern="09[0-9]{9}" data-mobile-number placeholder="09171234567" />
                        <x-input label="Email" name="new_customer_email" type="email" placeholder="customer@example.com" />
                        <x-input label="Address or location" name="new_customer_address" placeholder="Optional address or pickup area" />
                    </fieldset>
                    <p class="text-xs text-slate-600" x-show="customerMode === 'new'">Name and at least one contact method (mobile number or email) are required.</p>
                </fieldset>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input
                        label="Device"
                        name="device"
                        placeholder="e.g., iPhone 14, Samsung TV"
                        :value="old('device', request('device'))"
                        required
                    />

                    <x-select
                        label="Technician"
                        name="technician_id"
                        :options="$technicians->pluck('name', 'id')"
                        placeholder="Assign technician"
                        value="{{ $defaultTechnicianId }}"
                    />
                </div>

                <div>
                    <label for="issue_description" class="block text-sm font-medium text-gray-700 mb-1">
                        Reported issue
                    </label>
                    <textarea id="issue_description" name="issue_description" rows="4" placeholder="Describe the issue and damage..."
                              class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-green-500">{{ old('issue_description') }}</textarea>
                    @if ($errors->has('issue_description'))
                        <p class="text-red-500 text-sm mt-1">{{ $errors->first('issue_description') }}</p>
                    @endif
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-select
                        label="Status"
                        name="status"
                        x-model="status"
                        :options="['pending' => 'Pending', 'in_progress' => 'In Progress', 'completed' => 'Completed', 'released' => 'Released']"
                        value="pending"
                        required
                    />

                    <x-input
                        label="Estimated Cost (₱)"
                        name="estimated_cost"
                        type="number"
                        step="0.01"
                        placeholder="0.00"
                    />
                </div>

                <div class="pt-4 flex justify-end gap-3">
                    <x-button href="{{ route('app.repair-jobs.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary">
                        <i class="fas fa-save"></i> Create repair job
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

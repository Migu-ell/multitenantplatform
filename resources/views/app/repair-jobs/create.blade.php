<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.repair-jobs.index') }}" class="text-green-600 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Repair Jobs
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Create Repair Job</h1>
            <p class="text-gray-600 mt-2">Register a new repair job</p>
        </div>
        
        <!-- Create Form -->
        <x-card>
            <x-form-errors />
            
            <form action="{{ route('app.repair-jobs.store') }}" method="POST" class="space-y-6">
                @csrf
                
                <x-select 
                    label="Customer" 
                    name="customer_id" 
                    :options="$customers->pluck('name', 'id')"
                    placeholder="Select customer"
                />

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input 
                        label="Device" 
                        name="device" 
                        placeholder="e.g., iPhone 14, Samsung TV" 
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
                        Description / Issue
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
                        <i class="fas fa-save"></i> Create Job
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.repair-jobs.index') }}" class="text-green-600 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Repair Jobs
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Edit Repair Job: {{ $repairJob->customer?->name ?? 'N/A' }}</h1>
            <p class="text-gray-600 mt-2">Update job details and status</p>
        </div>
        
        <!-- Edit Form -->
        <x-card>
            <x-form-errors />
            @php
                $isTechnician = $isTechnician ?? false;
            @endphp
            
            <form action="{{ route('app.repair-jobs.update', $repairJob->id) }}" method="POST" class="space-y-6">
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
                        <p class="text-xs text-gray-500">Issue Description</p>
                        <p class="text-sm text-gray-900">{{ $repairJob->issue_description ?: 'N/A' }}</p>
                    </div>

                    <x-select 
                        label="Status" 
                        name="status" 
                        :options="['pending' => 'Pending', 'in_progress' => 'In Progress', 'completed' => 'Completed', 'released' => 'Released']" 
                        value="{{ $repairJob->status }}"
                        required
                    />

                    <div>
                        <label for="technician_notes" class="block text-sm font-medium text-gray-700 mb-1">
                            Technician Notes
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
                            Description / Issue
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
                        <i class="fas fa-save"></i> Update Job
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

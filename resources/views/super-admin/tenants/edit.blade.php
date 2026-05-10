<x-layouts.super-admin>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('admin.tenants.index') }}" class="text-green-600 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Tenants
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Edit Tenant: {{ $tenant->shop_name }}</h1>
            <p class="text-gray-600 mt-2">Update tenant information</p>
        </div>
        
        <!-- Edit Form -->
        <x-card title="Tenant Information">
            <x-form-errors />
            
            <form action="{{ route('admin.tenants.update', $tenant->id) }}" method="POST" class="space-y-6">
                @csrf
                @method('PUT')
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input 
                        label="Shop Name" 
                        name="shop_name" 
                        value="{{ $tenant->shop_name }}"
                        placeholder="e.g., TechRepair Shop" 
                        required
                    />
                    
                    <x-input 
                        label="Owner Name" 
                        name="owner_name" 
                        value="{{ $tenant->owner_name }}"
                        placeholder="Full name of shop owner" 
                        required
                    />
                </div>
                
                <x-input 
                    label="Shop Phone" 
                    name="phone_number" 
                    type="tel"
                    value="{{ $tenant->phone_number }}"
                    placeholder="+63 9XX XXXX XXX" 
                />
                
                <x-select 
                    label="Status" 
                    name="status" 
                    :options="['active' => 'Active', 'inactive' => 'Inactive']" 
                    value="{{ $tenant->status }}"
                    required
                />
                
                <div class="pt-4 flex justify-end gap-3">
                    <x-button href="{{ route('admin.tenants.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary">
                        <i class="fas fa-save"></i> Update Tenant
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.super-admin>

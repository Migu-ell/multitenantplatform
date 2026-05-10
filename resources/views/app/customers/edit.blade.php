<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.customers.index') }}" class="text-green-600 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Customers
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Edit Customer: {{ $customer->name }}</h1>
            <p class="text-gray-600 mt-2">Update customer information</p>
        </div>
        
        <!-- Edit Form -->
        <x-card>
            <x-form-errors />
            
            <form action="{{ route('app.customers.update', $customer->id) }}" method="POST" class="space-y-6">
                @csrf
                @method('PUT')
                
                <x-input 
                    label="Customer Name" 
                    name="name" 
                    value="{{ $customer->name }}"
                    placeholder="Full name" 
                    required
                />
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input 
                        label="Email" 
                        name="email" 
                        type="email"
                        value="{{ $customer->email }}"
                        placeholder="customer@example.com" 
                    />
                    
                    <x-input 
                        label="Contact Number" 
                        name="contact_number" 
                        type="tel"
                        value="{{ $customer->contact_number }}"
                        placeholder="+63 9XX XXXX XXX" 
                    />
                </div>
                
                <div class="pt-4 flex justify-end gap-3">
                    <x-button href="{{ route('app.customers.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary">
                        <i class="fas fa-save"></i> Update Customer
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

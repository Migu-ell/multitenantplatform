<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.products.index') }}" class="text-green-600 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Products
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Add New Product</h1>
            <p class="text-gray-600 mt-2">Create a new product for your inventory</p>
        </div>
        
        <!-- Create Form -->
        <x-card>
            <x-form-errors />
            
            <form action="{{ route('app.products.store') }}" method="POST" class="space-y-6">
                @csrf
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input 
                        label="SKU" 
                        name="sku" 
                        placeholder="e.g., PROD-001" 
                    />
                    
                    <x-input 
                        label="Product Name" 
                        name="name" 
                        placeholder="e.g., iPhone 14 Screen" 
                        required
                    />
                </div>
                
                <x-select 
                    label="Category" 
                    name="category_id" 
                    :options="$categories->pluck('name', 'id')"
                    placeholder="Select category"
                />
                
                <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                    <x-input 
                        label="Price (₱)" 
                        name="price" 
                        type="number"
                        step="0.01"
                        placeholder="0.00" 
                        required
                    />
                    
                    <x-input 
                        label="Cost (₱)" 
                        name="cost" 
                        type="number"
                        step="0.01"
                        placeholder="0.00" 
                    />
                    
                    <x-input 
                        label="Stock Quantity" 
                        name="stock" 
                        type="number"
                        placeholder="0" 
                        required
                    />
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input 
                        label="Unit of Measure (UOM)" 
                        name="uom" 
                        placeholder="e.g., pcs, box, set" 
                    />
                    
                    <x-input 
                        label="Low Stock Threshold" 
                        name="low_stock_threshold" 
                        type="number"
                        placeholder="Minimum stock level" 
                        value="10"
                        required
                    />
                </div>
                
                <div class="pt-4 flex justify-end gap-3">
                    <x-button href="{{ route('app.products.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary">
                        <i class="fas fa-save"></i> Create Product
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

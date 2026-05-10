<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.products.index') }}" class="text-green-600 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Products
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Edit Product: {{ $product->name }}</h1>
            <p class="text-gray-600 mt-2">Update product information</p>
        </div>
        
        <!-- Edit Form -->
        <x-card>
            <x-form-errors />
            
            <form action="{{ route('app.products.update', $product->id) }}" method="POST" class="space-y-6">
                @csrf
                @method('PUT')
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input 
                        label="SKU" 
                        name="sku" 
                        value="{{ $product->sku }}"
                        placeholder="e.g., PROD-001" 
                    />
                    
                    <x-input 
                        label="Product Name" 
                        name="name" 
                        value="{{ $product->name }}"
                        placeholder="e.g., iPhone 14 Screen" 
                        required
                    />
                </div>
                
                <x-select 
                    label="Category" 
                    name="category_id" 
                    :options="$categories->pluck('name', 'id')"
                    value="{{ $product->category_id }}"
                    placeholder="Select category"
                />
                
                <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                    <x-input 
                        label="Price (₱)" 
                        name="price" 
                        type="number"
                        step="0.01"
                        value="{{ $product->price }}"
                        placeholder="0.00" 
                        required
                    />
                    
                    <x-input 
                        label="Cost (₱)" 
                        name="cost" 
                        type="number"
                        step="0.01"
                        value="{{ $product->cost }}"
                        placeholder="0.00" 
                    />
                    
                    <x-input 
                        label="Stock Quantity" 
                        name="stock" 
                        type="number"
                        value="{{ $product->stock }}"
                        placeholder="0" 
                        required
                    />
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input 
                        label="Unit of Measure (UOM)" 
                        name="uom" 
                        value="{{ $product->uom }}"
                        placeholder="e.g., pcs, box, set" 
                    />
                    
                    <x-input 
                        label="Low Stock Threshold" 
                        name="low_stock_threshold" 
                        type="number"
                        value="{{ $product->low_stock_threshold }}"
                        placeholder="Minimum stock level" 
                        required
                    />
                </div>
                
                <div class="pt-4 flex justify-end gap-3">
                    <x-button href="{{ route('app.products.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary">
                        <i class="fas fa-save"></i> Update Product
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

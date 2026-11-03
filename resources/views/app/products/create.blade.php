<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.products.index') }}" class="text-green-700 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Products
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Add product</h1>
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

                <div>
                    <x-input label="Category" name="category_name" list="product-categories" maxlength="255" aria-describedby="category-hint" />
                    <datalist id="product-categories">
                        @foreach ($categories as $category)
                            <option value="{{ $category->name }}"></option>
                        @endforeach
                    </datalist>
                    <p id="category-hint" class="text-sm text-gray-600 mt-2">Choose an existing category or type a new one. Leave blank for no category.</p>
                </div>

                <div>
                    <label for="tracks_stock" class="block text-sm font-medium text-gray-700 mb-2">Inventory type</label>
                    <select id="tracks_stock" name="tracks_stock" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-green-500">
                        <option value="1" @selected(old('tracks_stock', '1') == '1')>Physical product — track stock</option>
                        <option value="0" @selected(old('tracks_stock', '1') == '0')>Fixed-price service — stock not tracked</option>
                    </select>
                    <p class="text-sm text-gray-600 mt-2">Add paper, ink, and other materials as separate products. Services must start with zero stock.</p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input
                        label="Price (₱)"
                        name="price"
                        type="number"
                        step="0.01"
                        placeholder="0.00"
                        required
                    />

                    <x-input
                        label="Opening stock (0 for services)"
                        name="stock"
                        type="number"
                        placeholder="0"
                        required
                    />
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input
                        label="Selling unit"
                        name="uom"
                        placeholder="e.g., pcs, box, set"
                    />

                    <x-input
                        label="Low stock alert at"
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
                        <i class="fas fa-save"></i> Add product
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

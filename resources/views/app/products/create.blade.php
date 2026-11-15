<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.products.index') }}" class="text-green-700 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Products
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Add product</h1>
            @unless (auth()->user()->permitsProductPricing())
                <p class="mt-3 text-sm text-slate-600">Save the product details as a draft. Your shop administrator will review the price and activate it for sale.</p>
            @endunless
        </div>

        <!-- Create Form -->
        <x-card>
            <x-form-errors />

            <form action="{{ route('app.products.store') }}" method="POST" class="space-y-6"
                  x-data="{ stockType: @js((string) old('tracks_stock', '1')), trackExpiry: @js((bool) old('tracks_expiry', false)), opening: @js((string) old('stock', '')) }">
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
                    <select id="tracks_stock" name="tracks_stock" x-model="stockType" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-green-500">
                        <option value="1" @selected(old('tracks_stock', '1') == '1')>Physical product — track stock</option>
                        <option value="0" @selected(old('tracks_stock', '1') == '0')>Fixed-price service — stock not tracked</option>
                    </select>
                    <p class="text-sm text-gray-600 mt-2">Add paper, ink, and other materials as separate products. Services must start with zero stock.</p>
                    <label x-show="stockType === '1'" class="mt-3 flex min-h-11 items-center gap-2 text-sm font-medium">
                        <input type="checkbox" name="tracks_expiry" value="1" x-model="trackExpiry" :disabled="stockType !== '1'" @checked(old('tracks_expiry'))>
                        Track labelled expiry dates for this product
                    </label>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    @if (auth()->user()->permitsProductPricing())
                    <x-input
                        label="Price (₱)"
                        name="price"
                        type="number"
                        step="0.01"
                        placeholder="0.00"
                        required
                    />
                    <x-input label="Cost (₱)" name="cost" type="number" min="0" step="0.01" placeholder="0.00" />
                    @endif

                    <x-input
                        label="Opening stock (0 for services)"
                        name="stock"
                        x-model="opening"
                        type="number"
                        min="0"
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

                <fieldset x-show="stockType === '1' && Number(opening) > 0" :disabled="stockType !== '1' || Number(opening) < 1" class="rounded-lg border border-slate-200 p-4">
                    <legend class="px-1 text-sm font-semibold">Opening stock delivery</legend>
                    <p class="mb-3 text-sm text-slate-600">Enter dates you can verify. Leave the received date blank if the original arrival is unknown.</p>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <x-input name="received_on" label="Received date" type="date" :max="now('Asia/Manila')->toDateString()" />
                        <div x-show="trackExpiry"><x-input name="expires_on" label="Expiry date on package" type="date" x-bind:disabled="!trackExpiry" /></div>
                        <x-input name="lot_code" label="Batch code on package (optional)" maxlength="100" />
                    </div>
                    <p x-show="trackExpiry" class="text-sm text-slate-600">Units with a missing expiry date are held until the shop administrator verifies the label.</p>
                </fieldset>
                <div class="pt-4 flex justify-end gap-3">
                    <x-button href="{{ route('app.products.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary">
                        <i class="fas fa-save"></i> {{ auth()->user()->permitsProductPricing() ? 'Add product' : 'Save draft' }}
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

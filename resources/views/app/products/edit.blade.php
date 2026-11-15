<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.products.index') }}" class="text-green-700 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Products
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Edit Product: {{ $product->name }}</h1>
            @if ($product->is_draft)
                <p class="mt-3 text-sm font-medium text-amber-800">Draft awaiting activation. Review the details, enter the selling price, then choose Save and activate.</p>
            @endif
        </div>

        <!-- Edit Form -->
        <x-card>
            <x-form-errors />

            <form action="{{ route('app.products.update', $product->id) }}" method="POST" class="space-y-6">
                @csrf
                @method('PUT')
                @if ($product->is_draft)
                    <input type="hidden" name="expected_review" value="{{ old('expected_review', $product->draftReviewToken()) }}">
                @endif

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

                <div>
                    <x-input label="Category" name="category_name" :value="$product->category?->name ?? ''" list="product-categories" maxlength="255" aria-describedby="category-hint" />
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
                        <option value="1" @selected(old('tracks_stock', $product->tracks_stock ? '1' : '0') == '1')>Physical product — track stock</option>
                        <option value="0" @selected(old('tracks_stock', $product->tracks_stock ? '1' : '0') == '0')>Fixed-price service — stock not tracked</option>
                    </select>
                    <p class="text-sm text-gray-600 mt-2">Add paper, ink, and other materials as separate products. To change a product into a service, correct its stock count to zero first.</p>
                    <input type="hidden" name="tracks_expiry" value="0">
                    <label class="mt-3 flex min-h-11 items-center gap-2 text-sm font-medium">
                        <input type="checkbox" name="tracks_expiry" value="1" @checked(old('tracks_expiry', $product->tracks_expiry))>
                        Track labelled expiry dates for this product
                    </label>
                    <p class="text-sm text-slate-600">For tracked products, a delivery needs a verified expiry date before sale.</p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input
                        label="Price (₱)"
                        name="price"
                        type="number"
                        step="0.01"
                        :value="$product->is_draft && (float) $product->price === 0.0 ? '' : $product->price"
                        placeholder="0.00"
                        required
                    />
                    <x-input label="Cost (₱)" name="cost" type="number" min="0" step="0.01" :value="$product->cost" />

                    <div><p class="text-sm font-medium text-gray-700">Current stock</p><p class="mt-2">{{ $product->tracks_stock ? $product->stock : 'Service — stock not tracked' }}</p><p class="text-sm text-gray-600 mt-2">Use the form below to add received stock or correct the count.</p></div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input
                        label="Selling unit"
                        name="uom"
                        value="{{ $product->uom }}"
                        placeholder="e.g., pcs, box, set"
                    />

                    <x-input
                        label="Low stock alert at"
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
                        <i class="fas fa-save"></i> {{ $product->is_draft ? 'Save draft' : 'Update Product' }}
                    </x-button>
                    @can('activate', $product)
                        <x-button type="submit" name="activate" value="1" variant="primary">Save and activate</x-button>
                    @endcan
                </div>
            </form>
        </x-card>

        @if ($product->tracks_stock)
            <x-card class="mt-6">
                <h2 class="text-xl font-semibold text-gray-900">Update stock</h2>
                <p class="text-sm text-gray-600 mt-2 mb-6">Current count: {{ $product->stock }}. Restocking adds units; a correction replaces the count. Your name and reason are recorded.</p>
                <form action="{{ route('app.products.stock', $product) }}" method="POST" class="space-y-6" data-confirm-title="Save stock change?" data-confirm-message="Update stock for {{ $product->name }}. Check the movement, units and reason before finalizing. This writes an inventory movement under your account."
                      x-data="{ movement: @js(old('movement_type', 'restock')), quantity: @js((string) old('quantity', '')) }">
                    @csrf
                    <input type="hidden" name="expected_stock" value="{{ $product->stock }}">
                    <div>
                        <label for="movement_type" class="block text-sm font-medium text-gray-700 mb-2">Movement</label>
                        <select id="movement_type" name="movement_type" x-model="movement" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-green-500">
                            <option value="restock" @selected(old('movement_type') === 'restock')>Restock — add received units</option>
                            <option value="count_correction" @selected(old('movement_type') === 'count_correction')>Correct count — set verified total</option>
                        </select>
                    </div>
                    <x-input label="Units received / verified count" name="quantity" type="number" min="0" step="1" x-model="quantity" required />
                    <fieldset x-show="movement === 'restock' || Number(quantity) > {{ $product->stock }}" :disabled="movement === 'count_correction' && Number(quantity) <= {{ $product->stock }}">
                        @include('app.products.deliveries.dates')
                    </fieldset>
                    <fieldset x-show="movement === 'count_correction' && Number(quantity) < {{ $product->stock }}" :disabled="movement !== 'count_correction' || Number(quantity) >= {{ $product->stock }}" class="space-y-3">
                        <legend class="mb-2 font-semibold">Deliveries being removed</legend>
                        <p class="text-sm text-slate-600">Enter the units removed from each delivery. Their total must match the reduction.</p>
                        @foreach ($deliveries as $delivery)
                            <div x-data="{ removed: @js((int) old('delivery_allocations.'.$delivery->id.'.quantity', 0)) }">
                                <input type="hidden" name="delivery_allocations[{{ $delivery->id }}][delivery_id]" value="{{ $delivery->id }}" :disabled="Number(removed) < 1">
                                <label for="removed-{{ $delivery->id }}" class="form-label">#{{ $delivery->id }} · {{ $delivery->lot_code ?: 'No batch code' }} · {{ $delivery->remaining_quantity }} remaining</label>
                                <input id="removed-{{ $delivery->id }}" name="delivery_allocations[{{ $delivery->id }}][quantity]" class="form-control" type="number" min="0" step="1" max="{{ $delivery->remaining_quantity }}" x-model="removed" :name="Number(removed) > 0 ? 'delivery_allocations[{{ $delivery->id }}][quantity]' : null">
                            </div>
                        @endforeach
                    </fieldset>
                    <x-input label="Reason or delivery reference" name="reason" maxlength="1000" required />
                    <x-button type="submit" variant="primary">Save stock change</x-button>
                </form>
                <h3 class="font-semibold mt-8 mb-3">Recent stock changes</h3>
                <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Stock movement history"><table class="table-soft w-full"><thead><tr><th>When</th><th>By</th><th>Movement</th><th>Count</th><th>Reason</th></tr></thead><tbody>
                    @forelse ($stockLogs as $log)
                        <tr><td>{{ $log->created_at->format('M d, Y H:i') }}</td><td>{{ $log->actionBy?->name ?? 'Former user' }}</td><td>{{ str_replace('_', ' ', $log->action_type) }}</td><td>{{ $log->old_stock }} → {{ $log->new_stock }}</td><td>{{ $log->note }}</td></tr>
                    @empty
                        <tr><td colspan="5">No stock movements recorded yet.</td></tr>
                    @endforelse
                </tbody></table></div>
            </x-card>
        @endif
        @include('app.products.deliveries.balances')
    </div>
</x-layouts.app>

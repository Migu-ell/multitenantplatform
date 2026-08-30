<x-layouts.app title="Edit product">
    <div class="page-shell max-w-4xl">
        <header>
            <a href="{{ route('app.products.index') }}" class="btn-ghost -ml-3 mb-3">
                <x-lucide name="arrow-right" class="h-4 w-4 rotate-180" />
                Back to inventory
            </a>

            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h1 class="page-heading">Edit product</h1>
                    <p class="page-subheading break-words">{{ $product->name }}</p>
                </div>
                <x-badge :status="$product->is_active ? 'active' : 'inactive'">
                    {{ $product->is_active ? 'Active' : 'Archived' }}
                </x-badge>
            </div>
        </header>

        <x-card>
            <x-form-errors />

            <form action="{{ route('app.products.update', $product->id) }}" method="POST" class="space-y-6">
                @csrf
                @method('PUT')

                <section aria-labelledby="edit-product-details-heading">
                    <div class="mb-5">
                        <h2 id="edit-product-details-heading" class="section-heading">Product details</h2>
                        <p class="section-description">
                            Update the catalog information without changing the current stock quantity.
                        </p>
                    </div>

                    <div class="grid grid-cols-1 gap-x-6 md:grid-cols-2">
                        <x-input
                            label="SKU"
                            name="sku"
                            value="{{ $product->sku }}"
                            maxlength="100"
                            autocomplete="off"
                            placeholder="Example: PROD-001"
                            helper="Optional. Use a unique stock-keeping code."
                        />

                        <x-input
                            label="Product name"
                            name="name"
                            value="{{ $product->name }}"
                            maxlength="100"
                            autocomplete="off"
                            placeholder="Example: iPhone 14 screen"
                            required
                        />
                    </div>

                    <x-select
                        label="Category"
                        name="category_id"
                        :options="$categories->pluck('name', 'id')"
                        value="{{ $product->category_id }}"
                        placeholder="No category"
                        helper="Choose an existing category. Category management is not available here."
                    />
                </section>

                <section class="border-t border-divider pt-6" aria-labelledby="edit-pricing-heading">
                    <div class="mb-5">
                        <h2 id="edit-pricing-heading" class="section-heading">Pricing and inventory details</h2>
                        <p class="section-description">
                            Current stock is shown for reference and is not editable from this form.
                        </p>
                    </div>

                    <div class="grid grid-cols-1 gap-x-6 md:grid-cols-3">
                        <x-input
                            label="Selling price (₱)"
                            name="price"
                            type="number"
                            inputmode="decimal"
                            min="0"
                            max="99999999.99"
                            step="0.01"
                            value="{{ $product->price }}"
                            placeholder="0.00"
                            required
                        />

                        <x-input
                            label="Cost (₱)"
                            name="cost"
                            type="number"
                            inputmode="decimal"
                            min="0"
                            max="99999999.99"
                            step="0.01"
                            value="{{ $product->cost }}"
                            placeholder="0.00"
                        />

                        <div class="field-group mb-4">
                            <p id="current-stock-label" class="form-label">Current stock</p>
                            <div
                                class="flex min-h-control items-center rounded-control bg-surface-subtle px-3 py-2 text-app-body text-ink"
                                aria-labelledby="current-stock-label"
                            >
                                <span class="tabular-data font-semibold">{{ number_format($product->stock) }}</span>
                                <span class="ml-1 text-ink-muted">{{ $product->uom ?: 'units' }}</span>
                            </div>
                            <p class="form-help">Stock changes are not available from this product form.</p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-x-6 md:grid-cols-2">
                        <x-input
                            label="Unit of measure (UOM)"
                            name="uom"
                            value="{{ $product->uom }}"
                            maxlength="50"
                            autocomplete="off"
                            placeholder="Example: piece, box, set"
                        />

                        <x-input
                            label="Low-stock threshold"
                            name="low_stock_threshold"
                            type="number"
                            inputmode="numeric"
                            min="0"
                            max="2147483647"
                            step="1"
                            value="{{ $product->low_stock_threshold }}"
                            placeholder="10"
                            helper="The inventory list flags stock at or below this quantity."
                            required
                        />
                    </div>
                </section>

                <div class="flex flex-col-reverse gap-3 border-t border-divider pt-5 sm:flex-row sm:justify-end">
                    <x-button
                        href="{{ route('app.products.index') }}"
                        variant="secondary"
                        class="w-full sm:w-auto"
                    >
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary" class="w-full sm:w-auto">
                        Save changes
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

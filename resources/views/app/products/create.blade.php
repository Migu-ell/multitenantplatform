<x-layouts.app title="Add product">
    <div class="page-shell max-w-4xl">
        <header>
            <a href="{{ route('app.products.index') }}" class="btn-ghost -ml-3 mb-3">
                <x-lucide name="arrow-right" class="h-4 w-4 rotate-180" />
                Back to inventory
            </a>
            <h1 class="page-heading">Add product</h1>
            <p class="page-subheading">
                Create a catalog item and record its opening stock for this shop.
            </p>
        </header>

        <x-card>
            <x-form-errors />

            <form action="{{ route('app.products.store') }}" method="POST" class="space-y-6">
                @csrf

                <section aria-labelledby="product-identity-heading">
                    <div class="mb-5">
                        <h2 id="product-identity-heading" class="section-heading">Product details</h2>
                        <p class="section-description">
                            Use a clear name and choose from the shop's existing categories.
                        </p>
                    </div>

                    <div class="grid grid-cols-1 gap-x-6 md:grid-cols-2">
                        <x-input
                            label="SKU"
                            name="sku"
                            maxlength="100"
                            autocomplete="off"
                            placeholder="Example: PROD-001"
                            helper="Optional. Use a unique stock-keeping code."
                        />

                        <x-input
                            label="Product name"
                            name="name"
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
                        placeholder="No category"
                        helper="Choose an existing category. Category management is not available here."
                    />
                </section>

                <section class="border-t border-divider pt-6" aria-labelledby="product-inventory-heading">
                    <div class="mb-5">
                        <h2 id="product-inventory-heading" class="section-heading">Pricing and stock</h2>
                        <p class="section-description">
                            Enter non-negative amounts. Opening stock is recorded when the product is created.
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
                            placeholder="0.00"
                        />

                        <x-input
                            label="Opening stock"
                            name="stock"
                            type="number"
                            inputmode="numeric"
                            min="0"
                            max="2147483647"
                            step="1"
                            placeholder="0"
                            required
                        />
                    </div>

                    <div class="grid grid-cols-1 gap-x-6 md:grid-cols-2">
                        <x-input
                            label="Unit of measure (UOM)"
                            name="uom"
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
                            placeholder="10"
                            value="10"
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
                        Create product
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

<x-layouts.app title="Product inventory">
    <div class="page-shell">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="page-heading">Product inventory</h1>
                <p class="page-subheading">
                    Review pricing, stock levels, and availability across your shop catalog.
                </p>
            </div>

            <div class="grid grid-cols-2 gap-3 sm:flex sm:items-center">
                <x-button
                    href="{{ route('app.products.import.form') }}"
                    variant="secondary"
                    class="w-full sm:w-auto"
                >
                    Import products
                </x-button>
                <x-button
                    href="{{ route('app.products.create') }}"
                    variant="primary"
                    class="w-full sm:w-auto"
                >
                    Add product
                </x-button>
            </div>
        </header>

        @if ($products->count() > 0)
            <section aria-labelledby="product-list-heading">
                <h2 id="product-list-heading" class="sr-only">Products</h2>

                <div class="space-y-3 md:hidden">
                    @foreach ($products as $product)
                        @php
                            $isLowStock = $product->stock <= $product->low_stock_threshold;
                        @endphp

                        <article class="overflow-hidden rounded-surface border border-divider bg-surface">
                            <div class="p-4">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <h3 class="break-words text-app-title text-ink">{{ $product->name }}</h3>
                                        <p class="mt-1 break-all text-app-body-sm text-ink-muted">
                                            SKU: {{ $product->sku ?: 'Not assigned' }}
                                        </p>
                                    </div>

                                    <x-badge :status="$product->is_active ? 'active' : 'inactive'">
                                        {{ $product->is_active ? 'Active' : 'Archived' }}
                                    </x-badge>
                                </div>

                                <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-3 text-app-body-sm">
                                    <div>
                                        <dt class="text-ink-muted">Category</dt>
                                        <dd class="mt-0.5 break-words font-medium text-ink">
                                            {{ $product->category?->name ?? 'Uncategorized' }}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-ink-muted">Price</dt>
                                        <dd class="mt-0.5 tabular-data font-semibold text-ink">
                                            ₱{{ number_format($product->price, 2) }}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-ink-muted">Cost</dt>
                                        <dd class="mt-0.5 tabular-data font-medium text-ink">
                                            ₱{{ number_format($product->cost, 2) }}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-ink-muted">Current stock</dt>
                                        <dd class="mt-0.5 flex flex-wrap items-center gap-2 font-medium text-ink">
                                            <span class="tabular-data">
                                                {{ number_format($product->stock) }} {{ $product->uom ?: 'units' }}
                                            </span>
                                            @if ($isLowStock)
                                                <x-badge status="{{ $product->stock <= 0 ? 'out_of_stock' : 'low_stock' }}">
                                                    {{ $product->stock <= 0 ? 'Out of stock' : 'Low stock' }}
                                                </x-badge>
                                            @endif
                                        </dd>
                                    </div>
                                </dl>
                            </div>

                            <div class="flex flex-wrap gap-2 border-t border-divider bg-surface-subtle px-4 py-3">
                                <a
                                    href="{{ route('app.products.edit', $product->id) }}"
                                    class="action-link flex-1 sm:flex-none"
                                >
                                    Edit product
                                </a>

                                @if ($product->is_active)
                                    <form
                                        action="{{ route('app.products.destroy', $product->id) }}"
                                        method="POST"
                                        class="flex-1 sm:flex-none"
                                        onsubmit="return confirm('Archive this product? It will remain in your records but will no longer be active.')"
                                    >
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="action-link-danger w-full">
                                            Archive
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>

                <div
                    class="table-region hidden md:block"
                    role="region"
                    aria-label="Product inventory table"
                    tabindex="0"
                >
                    <table class="table-soft min-w-[68rem]">
                        <caption class="sr-only">
                            Product names, categories, prices, costs, stock, units, availability, and actions
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">SKU</th>
                                <th scope="col">Product name</th>
                                <th scope="col">Category</th>
                                <th scope="col" class="text-right">Price</th>
                                <th scope="col" class="text-right">Cost</th>
                                <th scope="col">Stock</th>
                                <th scope="col">UOM</th>
                                <th scope="col">Status</th>
                                <th scope="col"><span class="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($products as $product)
                                @php
                                    $isLowStock = $product->stock <= $product->low_stock_threshold;
                                @endphp

                                <tr>
                                    <td class="max-w-40 break-all font-medium">{{ $product->sku ?: 'Not assigned' }}</td>
                                    <td class="max-w-56 break-words font-semibold">{{ $product->name }}</td>
                                    <td class="max-w-44 break-words text-ink-muted">
                                        {{ $product->category?->name ?? 'Uncategorized' }}
                                    </td>
                                    <td class="numeric-cell font-semibold">
                                        ₱{{ number_format($product->price, 2) }}
                                    </td>
                                    <td class="numeric-cell text-ink-muted">
                                        ₱{{ number_format($product->cost, 2) }}
                                    </td>
                                    <td>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="tabular-data font-medium">{{ number_format($product->stock) }}</span>
                                            @if ($isLowStock)
                                                <x-badge status="{{ $product->stock <= 0 ? 'out_of_stock' : 'low_stock' }}">
                                                    {{ $product->stock <= 0 ? 'Out' : 'Low' }}
                                                </x-badge>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="text-ink-muted">{{ $product->uom ?: 'Not set' }}</td>
                                    <td>
                                        <x-badge :status="$product->is_active ? 'active' : 'inactive'">
                                            {{ $product->is_active ? 'Active' : 'Archived' }}
                                        </x-badge>
                                    </td>
                                    <td>
                                        <div class="flex justify-end gap-2">
                                            <a
                                                href="{{ route('app.products.edit', $product->id) }}"
                                                class="action-link"
                                            >
                                                Edit
                                            </a>

                                            @if ($product->is_active)
                                                <form
                                                    action="{{ route('app.products.destroy', $product->id) }}"
                                                    method="POST"
                                                    onsubmit="return confirm('Archive this product? It will remain in your records but will no longer be active.')"
                                                >
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="action-link-danger">
                                                        Archive
                                                    </button>
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @else
            <section class="empty-state" aria-labelledby="empty-products-title">
                <x-lucide name="package" class="mx-auto h-8 w-8 text-ink-muted" />
                <h2 id="empty-products-title" class="empty-state-title mt-3">No products yet</h2>
                <p class="empty-state-copy">
                    Add your first product manually, or import a supported legacy inventory file.
                </p>
                <div class="mt-5 flex flex-col justify-center gap-3 sm:flex-row">
                    <x-button href="{{ route('app.products.create') }}" variant="primary">
                        Add product
                    </x-button>
                    <x-button href="{{ route('app.products.import.form') }}" variant="secondary">
                        Import products
                    </x-button>
                </div>
            </section>
        @endif

        @if ($products->hasPages())
            <div>
                {{ $products->links() }}
            </div>
        @endif
    </div>
</x-layouts.app>

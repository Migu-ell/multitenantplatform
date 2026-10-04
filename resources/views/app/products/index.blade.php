<x-layouts.app :fixed-viewport="true">
    <div class="mx-auto flex h-full min-h-0 w-full max-w-7xl flex-col gap-4">
        <x-records-hero eyebrow="Shop Admin Inventory" title="Products Inventory"
                        description="Manage your shop's product catalog and keep stock ready for every sale."
                        :stats="[
                            ['label' => 'Products', 'value' => number_format($products->total())],
                            ['label' => 'Low Stock', 'value' => number_format($lowStockCount)],
                        ]">
            <x-slot:actions>
                <x-button href="{{ route('app.products.import.form') }}" variant="secondary">
                    <i class="fas fa-file-import"></i> Import
                </x-button>
                <x-button href="{{ route('app.products.create') }}" variant="primary">
                    <i class="fas fa-plus"></i> Add Product
                </x-button>
            </x-slot:actions>
        </x-records-hero>

        <section class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm" aria-label="Products inventory">
            @php
                $columnWidths = [12, 19, 14, 9, 9, 11, 7, 19];
            @endphp
            <div class="flex shrink-0 flex-wrap items-center gap-3 border-b border-slate-200 px-4 py-3 sm:px-5">
                <form method="GET" action="{{ route('app.products.index') }}" role="search" class="flex w-full max-w-xl items-center gap-2">
                    <input type="hidden" name="per_page" value="{{ $products->perPage() }}">
                    <label for="product-search" class="sr-only">Search products</label>
                    <div class="relative min-w-0 flex-1">
                        <x-lucide name="search" class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-500" aria-hidden="true" />
                        <input id="product-search" type="search" name="q" value="{{ $search }}"
                               placeholder="Search SKU, product, or category"
                               class="h-10 w-full rounded-lg border border-slate-300 bg-white pl-9 pr-3 text-sm text-slate-900 placeholder:text-slate-500 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20">
                    </div>
                    <button type="submit" class="inline-flex h-10 items-center justify-center rounded-lg bg-teal-700 px-4 text-sm font-semibold text-white transition hover:bg-teal-800 focus:outline-none focus:ring-2 focus:ring-teal-600 focus:ring-offset-2">Search</button>
                </form>
                @if ($search !== '')
                    <a href="{{ route('app.products.index', ['per_page' => $products->perPage()]) }}" class="text-sm font-semibold text-teal-700 hover:text-teal-900">Clear search</a>
                @endif
            </div>
            @if ($products->isEmpty())
                <div class="flex min-h-0 flex-1 flex-col items-center justify-center px-6 text-center">
                    <i class="fas fa-box-open text-2xl text-slate-400" aria-hidden="true"></i>
                    <h2 class="mt-3 text-base font-semibold text-slate-900">{{ $search !== '' ? 'No matching products' : 'No products yet' }}</h2>
                    <p class="mt-1 text-sm text-slate-500">{{ $search !== '' ? 'Try another SKU, name, or category.' : 'Add a product or import your catalog to get started.' }}</p>
                    @if ($search === '')
                        <a href="{{ route('app.products.create') }}" class="mt-4 text-sm font-semibold text-teal-700 hover:text-teal-900">Add a product</a>
                    @endif
                </div>
            @else
                <div class="min-h-0 flex-1 overflow-x-auto">
                    <div class="flex h-full min-w-[840px] flex-col">
                        <div class="inventory-table-gutter shrink-0 overflow-y-auto">
                            <table class="inventory-table w-full table-fixed text-left" aria-hidden="true">
                                <colgroup>
                                    @foreach ($columnWidths as $width)
                                        <col style="width: {{ $width }}%">
                                    @endforeach
                                </colgroup>
                                <thead class="border-b border-slate-200 bg-slate-50 text-slate-700">
                                    <tr>
                                        <th>SKU</th><th>Product Name</th><th>Category</th><th>Price</th>
                                        <th>Cost</th><th>Stock</th><th>UOM</th><th>Actions</th>
                                    </tr>
                                </thead>
                            </table>
                        </div>
                        <div class="inventory-table-gutter min-h-0 flex-1 overflow-y-auto">
                            <table class="inventory-table w-full table-fixed text-left">
                                <colgroup>
                                    @foreach ($columnWidths as $width)
                                        <col style="width: {{ $width }}%">
                                    @endforeach
                                </colgroup>
                                <thead class="sr-only">
                                    <tr>
                                        <th>SKU</th><th>Product Name</th><th>Category</th><th>Price</th>
                                        <th>Cost</th><th>Stock</th><th>UOM</th><th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($products as $product)
                                        <tr>
                                            <td class="font-mono text-xs text-slate-900">{{ $product->sku }}</td>
                                            <td class="text-slate-900">{{ $product->name }}</td>
                                            <td class="text-slate-600">{{ $product->category?->name ?? 'Uncategorized' }}</td>
                                            <td class="font-semibold text-slate-900">₱{{ number_format($product->price, 2) }}</td>
                                            <td class="text-slate-600">₱{{ number_format($product->cost, 2) }}</td>
                                            <td>
                                                <div class="flex items-center gap-2">
                                                    <span class="text-slate-900">{{ $product->stock }}</span>
                                                    @if ($product->stock <= $product->low_stock_threshold)
                                                        <x-badge status="pending">Low</x-badge>
                                                    @endif
                                                </div>
                                            </td>
                                            <td class="text-slate-600">{{ $product->uom ?? 'N/A' }}</td>
                                            <td>
                                                <div class="flex items-center gap-2">
                                                    <a href="{{ route('app.products.edit', $product->id) }}" class="action-link">Edit</a>
                                                    <form action="{{ route('app.products.destroy', $product->id) }}" method="POST" class="inline" onsubmit="return confirm('Are you sure?')">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="action-link-danger">Delete</button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endif
            <x-records-pagination :paginator="$products" />
        </section>
    </div>
</x-layouts.app>

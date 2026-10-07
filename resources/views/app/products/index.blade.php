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
                $columnWidths = [11, 19, 13, 11, 11, 11, 8, 16];
                $sortableColumns = [
                    'sku' => 'SKU',
                    'name' => 'Product Name',
                    'category' => 'Category',
                    'price' => 'Price',
                    'cost' => 'Cost',
                    'stock' => 'Stock',
                    'uom' => 'UOM',
                ];
            @endphp
            <div class="flex shrink-0 flex-wrap items-center gap-3 border-b border-slate-200 px-4 py-3 sm:px-5">
                <form method="GET" action="{{ route('app.products.index') }}" role="search" class="flex w-full max-w-xl items-center gap-2">
                    <input type="hidden" name="per_page" value="{{ $products->perPage() }}">
                    @if ($sort)
                        <input type="hidden" name="sort" value="{{ $sort }}">
                        <input type="hidden" name="direction" value="{{ $direction }}">
                    @endif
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
                    <a href="{{ route('app.products.index', ['per_page' => $products->perPage(), 'sort' => $sort, 'direction' => $sort ? $direction : null]) }}" class="text-sm font-semibold text-teal-700 hover:text-teal-900">Clear search</a>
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
                            <table class="inventory-table w-full table-fixed text-left" aria-label="Sort products">
                                <colgroup>
                                    @foreach ($columnWidths as $width)
                                        <col style="width: {{ $width }}%">
                                    @endforeach
                                </colgroup>
                                <thead class="border-b border-slate-200 bg-slate-50 text-slate-700">
                                    <tr>
                                        @foreach ($sortableColumns as $column => $label)
                                            @php
                                                $active = $sort === $column;
                                                $nextDirection = $active && $direction === 'asc' ? 'desc' : 'asc';
                                            @endphp
                                            <th scope="col" @if ($active) aria-sort="{{ $direction === 'asc' ? 'ascending' : 'descending' }}" @endif>
                                                <a href="{{ route('app.products.index', ['q' => $search !== '' ? $search : null, 'per_page' => $products->perPage(), 'sort' => $column, 'direction' => $nextDirection]) }}"
                                                   aria-label="Sort by {{ $label }} {{ $nextDirection === 'asc' ? 'ascending' : 'descending' }}"
                                                   class="inline-flex items-center gap-1 whitespace-nowrap text-slate-700 transition hover:text-teal-700 focus-visible:rounded-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">
                                                    <span>{{ $label }}</span>
                                                    <x-lucide :name="$active ? ($direction === 'asc' ? 'arrow-up' : 'arrow-down') : 'arrow-up-down'"
                                                              class="h-3.5 w-3.5 shrink-0 {{ $active ? 'text-teal-700' : 'text-slate-400' }}" />
                                                </a>
                                            </th>
                                        @endforeach
                                        <th scope="col">Actions</th>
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
                                            <td class="whitespace-nowrap font-semibold text-slate-900">₱{{ number_format($product->price, 2) }}</td>
                                            <td class="whitespace-nowrap text-slate-600">₱{{ number_format($product->cost, 2) }}</td>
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

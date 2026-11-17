<x-layouts.app :fixed-viewport="true">
    <div x-data="productInventorySearch()" class="mx-auto flex h-full min-h-0 w-full max-w-7xl flex-col gap-4">
        <div id="inventory-summary">
        <x-page-summary-hero page="products" eyebrow="Inventory" title="Products Inventory"
                        description="Review products, prices, and stock counts."
                        :stats="$pageSummary">
            <x-slot:actions>
                <x-button href="{{ route('app.deliveries.index') }}" variant="secondary">Stock age and expiry</x-button>
                @can('export', \App\Models\Product::class)
                <details class="group" @click.outside="$el.removeAttribute('open')" @keydown.escape="if ($el.open) { $event.stopPropagation(); $el.removeAttribute('open'); $el.querySelector('summary').focus(); }">
                    <summary class="btn btn-secondary flex min-h-11 cursor-pointer list-none items-center gap-2 px-4 py-2.5 text-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-cyan-300 [&::-webkit-details-marker]:hidden">
                        File actions
                        <x-lucide name="chevron-down" class="h-4 w-4 transition-transform group-open:rotate-180" aria-hidden="true" />
                    </summary>
                    <div class="mt-2 flex flex-col gap-2">
                        <x-button :href="route('app.products.export', request()->only('q', 'sort', 'direction', 'stock_status', 'status'))" variant="secondary">
                            <x-lucide name="download" class="h-4 w-4" aria-hidden="true" /> Export CSV
                        </x-button>
                        <x-button href="{{ route('app.products.import.form') }}" variant="secondary">
                            <i class="fas fa-file-import" aria-hidden="true"></i> Import products
                        </x-button>
                    </div>
                </details>
                @endcan
                @can('create', \App\Models\Product::class)
                <x-button href="{{ route('app.products.create') }}" variant="primary">
                    <i class="fas fa-plus"></i> Add Product
                </x-button>
                @endcan
            </x-slot:actions>
        </x-page-summary-hero>
        </div>
        @if (session('success'))
            <p role="status" class="text-sm font-medium text-emerald-800">{{ session('success') }}</p>
        @endif

        <section class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm" aria-label="Products inventory">
            @php
                $filtered = $search !== '' || request('stock_status') || request('status', 'all') !== 'all';
                $columnWidths = [11, 24, 16, 12, 13, 8, 16];
                $sortableColumns = [
                    'sku' => 'SKU',
                    'name' => 'Product Name',
                    'category' => 'Category',
                    'price' => 'Price',
                    'stock' => 'Stock',
                    'uom' => 'UOM',
                ];
            @endphp
            <div class="flex shrink-0 flex-wrap items-center gap-3 border-b border-slate-200 px-4 py-3 sm:px-5">
                <form method="GET" action="{{ route('app.products.index') }}" role="search" class="flex w-full flex-wrap items-center gap-2" x-on:submit.prevent="searchNow">
                    <input type="hidden" name="per_page" value="{{ $products->perPage() }}">
                    @if (request('stock_status'))<input type="hidden" name="stock_status" value="{{ request('stock_status') }}">@endif
                    @if ($sort)
                        <input type="hidden" name="direction" value="{{ $direction }}">
                    @endif
                    <div class="min-w-40">
                        <label for="inventory-status" class="sr-only">Product status</label>
                        <select id="inventory-status" name="status" class="form-control w-full" x-on:change="searchNow">
                            @foreach (['all' => 'All products', 'active' => 'Active', 'draft' => 'Drafts awaiting activation', 'archived' => 'Archived'] as $value => $label)
                                <option value="{{ $value }}" @selected(request('status', 'all') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="min-w-40">
                        <label for="inventory-sort" class="sr-only">Sort</label>
                        <select id="inventory-sort" name="sort" class="form-control w-full" x-on:change="searchNow">
                            @foreach (['newest' => 'Newest first', 'oldest' => 'Oldest first', 'name_asc' => 'Name A–Z', 'name_desc' => 'Name Z–A'] as $value => $label)
                                <option value="{{ $value }}" @selected($sort === $value)>{{ $label }}</option>
                            @endforeach
                            @if (in_array($sort, ['sku', 'name', 'category', 'price', 'stock', 'uom'], true))
                                <option value="{{ $sort }}" selected>{{ ucfirst($sort) }} · {{ $direction === 'asc' ? 'Low to high' : 'High to low' }}</option>
                            @endif
                        </select>
                    </div>
                    <label for="product-search" class="sr-only">Search products</label>
                    <div class="relative min-w-0 w-full flex-none sm:flex-1">
                        <x-lucide name="search" class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-500" aria-hidden="true" />
                        <input id="product-search" type="search" name="q" value="{{ $search }}" x-model="query" x-on:input.debounce.300ms="searchNow"
                               placeholder="Search SKU, product, or category"
                               maxlength="100"
                               autocomplete="off"
                               class="h-10 w-full rounded-lg border border-slate-300 bg-white pl-9 pr-3 text-sm text-slate-900 placeholder:text-slate-500 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20">
                    </div>
                    <button type="submit" class="inline-flex h-10 items-center justify-center rounded-lg bg-teal-700 px-4 text-sm font-semibold text-white transition hover:bg-teal-800 focus:outline-none focus:ring-2 focus:ring-teal-600 focus:ring-offset-2">Search</button>
                </form>
                <button type="button" x-show="query.length > 0" x-cloak x-on:click="clearSearch" class="text-sm font-semibold text-teal-700 hover:text-teal-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">Clear search</button>
                <p class="sr-only" role="status" aria-live="polite" x-text="status"></p>
                <p x-cloak x-show="loading || status.startsWith('Search could not')" x-text="status" aria-hidden="true" class="text-sm text-slate-600"></p>
            </div>
            <div id="inventory-results" class="flex min-h-0 flex-1 flex-col" x-bind:aria-busy="loading.toString()">
            <p class="inventory-result-count sr-only">{{ number_format($products->total()) }} matching products</p>
            <div class="px-4 sm:px-5 shrink-0"><x-active-filters :clear-url="route('app.products.index')" :fields="['q' => 'Search', 'stock_status' => 'Stock', 'sort' => 'Sort', 'direction' => 'Direction', 'status' => 'Status']" /></div>
            @if ($products->isEmpty())
                <div class="flex min-h-0 flex-1 flex-col items-center justify-center px-6 text-center">
                    <i class="fas fa-box-open text-2xl text-slate-400" aria-hidden="true"></i>
                    <h2 class="mt-3 text-base font-semibold text-slate-900">{{ $filtered ? 'No matching products' : 'No products yet' }}</h2>
                    @if ($filtered)
                        <a href="{{ route('app.products.index') }}" class="mt-2 text-sm font-semibold text-teal-700 underline">Show all products</a>
                    @endif
                    @if (! $filtered && auth()->user()->can('create', \App\Models\Product::class))
                        <a href="{{ route('app.products.create') }}" class="mt-4 text-sm font-semibold text-teal-700 hover:text-teal-900">Add a product</a>
                    @endif
                </div>
            @else
                <div class="min-h-0 flex-1 overflow-x-auto">
                    <div class="flex h-full min-w-[960px] flex-col">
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
                                                <a href="{{ route('app.products.index', ['q' => $search !== '' ? $search : null, 'stock_status' => request('stock_status'), 'status' => request('status'), 'per_page' => $products->perPage(), 'sort' => $column, 'direction' => $nextDirection]) }}"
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
                        <div class="inventory-table-gutter min-h-0 flex-1 overflow-y-auto" tabindex="0" role="region" aria-label="Product rows">
                            <table class="inventory-table w-full table-fixed text-left">
                                <colgroup>
                                    @foreach ($columnWidths as $width)
                                        <col style="width: {{ $width }}%">
                                    @endforeach
                                </colgroup>
                                <thead class="sr-only">
                                    <tr>
                                        <th>SKU</th><th>Product Name</th><th>Category</th><th>Price</th>
                                        <th>Stock</th><th>UOM</th><th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($products as $product)
                                        <tr>
                                            <td class="font-mono text-xs text-slate-900">{{ $product->sku }}</td>
                                            <td class="text-slate-900">
                                                {{ $product->name }}
                                                @if ($product->is_draft)<span class="mt-1 block text-xs font-semibold text-amber-800">Draft</span>
                                                @elseif (! $product->is_active)<span class="mt-1 block text-xs text-slate-600">Archived</span>@endif
                                            </td>
                                            <td class="text-slate-600">{{ $product->category?->name ?? 'Uncategorized' }}</td>
                                            <td class="whitespace-nowrap font-semibold tabular-nums text-slate-900">{{ $product->is_draft ? 'Pending activation' : '₱'.number_format($product->price, 2) }}</td>
                                            <td>
                                                <div class="flex items-center gap-2">
                                                    <span class="text-slate-900">{{ $product->tracks_stock ? $product->stock : 'Service — not tracked' }}</span>
                                                    @if ($product->isLowStock())
                                                        <x-badge status="pending">Low</x-badge>
                                                    @endif
                                                </div>
                                            </td>
                                            <td class="text-slate-600">{{ $product->uom ?? 'N/A' }}</td>
                                            <td>
                                                <div class="flex items-center gap-2">
                                                    <a href="{{ route('app.products.edit', $product->id) }}" class="action-link">{{ auth()->user()->can('update', $product) ? 'Edit' : 'View' }}</a>
                                                    @can('delete', $product)
                                                    <form action="{{ route('app.products.destroy', $product->id) }}" method="POST" class="inline" data-confirm-title="Archive this product?" data-confirm-message="{{ $product->name }} will no longer be available for new sales. Existing receipts remain on record.">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="action-link-danger">Archive</button>
                                                    </form>
                                                    @endcan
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
            </div>
        </section>
    </div>
</x-layouts.app>

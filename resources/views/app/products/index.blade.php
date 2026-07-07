<x-layouts.app>
    <div class="page-shell">
        <!-- Page Header -->
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="page-heading">Products Inventory</h1>
                <p class="page-subheading">Manage your shop's product catalog</p>
            </div>
            <div class="flex items-center gap-2">
                <x-button href="{{ route('app.products.import.form') }}" variant="secondary">
                    <i class="fas fa-file-import"></i> Import
                </x-button>
                <x-button href="{{ route('app.products.create') }}" variant="primary">
                    <i class="fas fa-plus"></i> Add Product
                </x-button>
            </div>
        </div>
        
        <!-- Products Table -->
        <x-card>
            <div class="overflow-x-auto">
                <table class="table-soft w-full">
                    <thead>
                        <tr>
                            <th>SKU</th>
                            <th>Product Name</th>
                            <th>Category</th>
                            <th>Price</th>
                            <th>Cost</th>
                            <th>Stock</th>
                            <th>UOM</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($products as $product)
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
                                        <a href="{{ route('app.products.edit', $product->id) }}" 
                                           class="action-link">
                                            Edit
                                        </a>
                                        <form action="{{ route('app.products.destroy', $product->id) }}" 
                                              method="POST" class="inline"
                                              onsubmit="return confirm('Are you sure?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="action-link-danger">
                                                Delete
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="py-8 text-center text-slate-500">
                                    No products found. <a href="{{ route('app.products.create') }}" class="text-blue-600 hover:underline">Add one</a>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
        
        <!-- Pagination -->
        @if ($products->hasPages())
            <div class="mt-6">
                {{ $products->links() }}
            </div>
        @endif
    </div>
</x-layouts.app>

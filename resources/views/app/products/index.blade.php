<x-layouts.app>
    <div class="max-w-7xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8 flex justify-between items-center">
            <div>
                <h1 class="text-3xl font-bold text-gray-900">Products Inventory</h1>
                <p class="text-gray-600 mt-2">Manage your shop's product catalog</p>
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
                <table class="w-full text-sm">
                    <thead class="border-b border-gray-200">
                        <tr class="bg-gray-50">
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">SKU</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Product Name</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Category</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Price</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Cost</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Stock</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">UOM</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($products as $product)
                            <tr class="border-b border-gray-200 hover:bg-gray-50">
                                <td class="py-3 px-4 text-gray-900 font-mono text-xs">{{ $product->sku }}</td>
                                <td class="py-3 px-4 text-gray-900">{{ $product->name }}</td>
                                <td class="py-3 px-4 text-gray-600">{{ $product->category?->name ?? 'Uncategorized' }}</td>
                                <td class="py-3 px-4 text-gray-900 font-semibold">₱{{ number_format($product->price, 2) }}</td>
                                <td class="py-3 px-4 text-gray-600">₱{{ number_format($product->cost, 2) }}</td>
                                <td class="py-3 px-4">
                                    <div class="flex items-center gap-2">
                                        <span class="text-gray-900">{{ $product->stock }}</span>
                                        @if ($product->stock <= $product->low_stock_threshold)
                                            <x-badge status="pending">Low</x-badge>
                                        @endif
                                    </div>
                                </td>
                                <td class="py-3 px-4 text-gray-600">{{ $product->uom ?? 'N/A' }}</td>
                                <td class="py-3 px-4">
                                    <div class="flex items-center gap-2">
                                        <a href="{{ route('app.products.edit', $product->id) }}" 
                                           class="text-green-600 hover:text-green-900 text-sm font-medium">
                                            Edit
                                        </a>
                                        <form action="{{ route('app.products.destroy', $product->id) }}" 
                                              method="POST" class="inline"
                                              onsubmit="return confirm('Are you sure?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="text-red-600 hover:text-red-900 text-sm font-medium">
                                                Delete
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="py-8 text-center text-gray-500">
                                    No products found. <a href="{{ route('app.products.create') }}" class="text-green-600 hover:underline">Add one</a>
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

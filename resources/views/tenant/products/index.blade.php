@extends('layouts.app')

@section('title', 'Products')

@section('sidebar')
    <a href="/dashboard" class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">Dashboard</a>
    <a href="/products" class="flex items-center px-3 py-2 rounded-md bg-gray-700 text-white text-sm">Products</a>
    <a href="/customers" class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">Customers</a>
    <a href="/sales" class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">Sales</a>
    <a href="/repair-jobs" class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">Repair Jobs</a>
@endsection

@section('content')
<div class="mb-4 flex justify-between items-center">
    <div class="flex gap-2">
        <a href="{{ route('products.create') }}"
           class="px-4 py-2 bg-blue-600 text-white rounded-md text-sm hover:bg-blue-700">
            + Add Product
        </a>
        <a href="{{ route('products.import.form') }}"
           class="px-4 py-2 bg-green-600 text-white rounded-md text-sm hover:bg-green-700">
            Import SQL
        </a>
    </div>
    <input type="text" placeholder="Search products..."
        class="border rounded-md px-3 py-2 text-sm w-64"
        x-data
        x-on:input="
            let val = $event.target.value.toLowerCase();
            document.querySelectorAll('tbody tr').forEach(row => {
                row.style.display = row.textContent.toLowerCase().includes(val) ? '' : 'none';
            });
        ">
</div>

<div class="bg-white shadow rounded-lg overflow-hidden">
    <table class="min-w-full divide-y divide-gray-200">
        <thead class="bg-gray-50">
            <tr>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Product</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">SKU</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Category</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Price</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Stock</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Status</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Actions</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200">
            @forelse($products as $product)
            <tr>
                <td class="px-6 py-4">
                    <div class="text-sm font-medium text-gray-900">{{ $product->name }}</div>
                    @if($product->uom)
                        <div class="text-xs text-gray-500">{{ $product->uom }}</div>
                    @endif
                </td>
                <td class="px-6 py-4 text-sm text-gray-600">{{ $product->sku ?? '—' }}</td>
                <td class="px-6 py-4 text-sm text-gray-600">{{ $product->category->name ?? '—' }}</td>
                <td class="px-6 py-4 text-sm text-gray-900">₱{{ number_format($product->price, 2) }}</td>
                <td class="px-6 py-4">
                    <span class="text-sm {{ $product->isLowStock() ? 'text-red-600 font-semibold' : 'text-gray-900' }}">
                        {{ $product->stock }}
                    </span>
                </td>
                <td class="px-6 py-4">
                    <span class="px-2 py-1 text-xs rounded-full
                        {{ $product->is_active ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-600' }}">
                        {{ $product->is_active ? 'Active' : 'Inactive' }}
                    </span>
                </td>
                <td class="px-6 py-4 text-sm space-x-2">
                    <a href="{{ route('products.show', $product) }}" class="text-blue-600 hover:underline">View</a>
                    <a href="{{ route('products.edit', $product) }}" class="text-yellow-600 hover:underline">Edit</a>
                    <form method="POST" action="{{ route('products.destroy', $product) }}" class="inline"
                          onsubmit="return confirm('Delete this product?')">
                        @csrf @method('DELETE')
                        <button type="submit" class="text-red-600 hover:underline">Delete</button>
                    </form>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="7" class="px-6 py-4 text-center text-gray-500">No products yet.</td>
            </tr>
            @endforelse
        </tbody>
    </table>
    <div class="px-6 py-4">{{ $products->links() }}</div>
</div>
@endsection
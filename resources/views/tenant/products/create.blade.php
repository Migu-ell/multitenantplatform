@extends('layouts.app')

@section('title', 'Add Product')

@section('sidebar')
    <a href="/dashboard" class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">Dashboard</a>
    <a href="/products" class="flex items-center px-3 py-2 rounded-md bg-gray-700 text-white text-sm">Products</a>
    <a href="/customers" class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">Customers</a>
    <a href="/sales" class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">Sales</a>
    <a href="/repair-jobs" class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">Repair Jobs</a>
@endsection

@section('content')
<div class="max-w-2xl bg-white shadow rounded-lg p-6">
    <form method="POST" action="{{ route('products.store') }}">
        @csrf
        <div class="grid grid-cols-2 gap-4">
            <div class="col-span-2">
                <label class="block text-sm font-medium text-gray-700">Product Name</label>
                <input type="text" name="name" value="{{ old('name') }}"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                @error('name')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">SKU</label>
                <input type="text" name="sku" value="{{ old('sku') }}"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Category</label>
                <select name="category_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                    <option value="">-- No Category --</option>
                    @foreach($categories as $cat)
                        <option value="{{ $cat->id }}" {{ old('category_id') == $cat->id ? 'selected' : '' }}>
                            {{ $cat->name }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Price (₱)</label>
                <input type="number" name="price" value="{{ old('price', 0) }}" step="0.01"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                @error('price')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Cost (₱)</label>
                <input type="number" name="cost" value="{{ old('cost', 0) }}" step="0.01"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Stock</label>
                <input type="number" name="stock" value="{{ old('stock', 0) }}"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                @error('stock')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Low Stock Threshold</label>
                <input type="number" name="low_stock_threshold" value="{{ old('low_stock_threshold', 10) }}"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">UOM (e.g. Piece, Meter)</label>
                <input type="text" name="uom" value="{{ old('uom') }}"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Alt UOM (e.g. Roll)</label>
                <input type="text" name="alt_uom" value="{{ old('alt_uom') }}"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Alt Factor (1 Roll = ? Meters)</label>
                <input type="number" name="alt_factor" value="{{ old('alt_factor', 1) }}" step="0.01"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">Alt Price (₱)</label>
                <input type="number" name="alt_price" value="{{ old('alt_price') }}" step="0.01"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
            </div>
        </div>

        <div class="mt-6 flex gap-3">
            <button type="submit"
                class="px-4 py-2 bg-blue-600 text-white rounded-md text-sm hover:bg-blue-700">
                Save Product
            </button>
            <a href="{{ route('products.index') }}"
                class="px-4 py-2 bg-gray-200 text-gray-700 rounded-md text-sm hover:bg-gray-300">
                Cancel
            </a>
        </div>
    </form>
</div>
@endsection
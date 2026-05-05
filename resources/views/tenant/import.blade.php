@extends('layouts.app')

@section('title', 'Import Data')

@section('sidebar')
    <a href="/dashboard" class="flex items-center px-3 py-2 rounded-md text-gray-300 hover:bg-gray-700 text-sm">Dashboard</a>
    <a href="/products" class="flex items-center px-3 py-2 rounded-md bg-gray-700 text-white text-sm">Products</a>
@endsection

@section('content')
<div class="max-w-lg bg-white shadow rounded-lg p-6">
    <p class="text-sm text-gray-600 mb-6">
        Upload your exported SQL file from DB Browser for SQLite.
        This will import all products, categories, customers, and sales history from Fusion.
    </p>

    @if(session('error'))
        <div class="mb-4 px-4 py-3 bg-red-100 border border-red-400 text-red-800 rounded text-sm">
            {{ session('error') }}
        </div>
    @endif

    <form method="POST" action="{{ route('products.import') }}" enctype="multipart/form-data">
        @csrf
        <div>
            <label class="block text-sm font-medium text-gray-700">SQL File</label>
            <input type="file" name="sql_file" accept=".sql,.txt"
                class="mt-1 block w-full text-sm text-gray-500 border border-gray-300 rounded-md p-2">
            @error('sql_file')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
        </div>

        <div class="mt-6 flex gap-3">
            <button type="submit"
                class="px-4 py-2 bg-green-600 text-white rounded-md text-sm hover:bg-green-700">
                Import Data
            </button>
            <a href="{{ route('products.index') }}"
                class="px-4 py-2 bg-gray-200 text-gray-700 rounded-md text-sm hover:bg-gray-300">
                Cancel
            </a>
        </div>
    </form>
</div>
@endsection
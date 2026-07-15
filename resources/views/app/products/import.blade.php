<x-layouts.app>
    <div class="max-w-3xl mx-auto">
        <div class="mb-8">
            <a href="{{ route('app.products.index') }}" class="text-green-600 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Products
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Import Data</h1>
            <p class="text-gray-600 mt-2">Import categories and products from a CessNet legacy SQLite export (v1).</p>
        </div>

        <x-card>
            @if(session('error'))
                <div class="mb-4 px-4 py-3 bg-red-100 border border-red-400 text-red-800 rounded text-sm">
                    {{ session('error') }}
                </div>
            @endif

            <div class="mb-6 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                Only category and product records are imported. Users, customers, sales, quotations, repairs,
                packages, returns, activity logs, and every other table in the SQL file are ignored.
            </div>

            <form method="POST" action="{{ route('app.products.import') }}" enctype="multipart/form-data" class="space-y-6">
                @csrf
                <div>
                    <label class="block text-sm font-medium text-gray-700">SQL File</label>
                    <input type="file" name="sql_file" accept=".sql,.txt"
                        class="mt-1 block w-full text-sm text-gray-500 border border-gray-300 rounded-md p-2">
                    @error('sql_file')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
                </div>

                <div class="flex gap-3">
                    <x-button type="submit" variant="primary">
                        Import Data
                    </x-button>
                    <x-button href="{{ route('app.products.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>

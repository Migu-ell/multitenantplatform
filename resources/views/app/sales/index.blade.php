<x-layouts.app>
    <div class="max-w-7xl mx-auto">
        @php
            $isCashier = auth()->user()->role === 'cashier';
        @endphp
        <!-- Page Header -->
        <div class="mb-8 flex justify-between items-center">
            <div>
                <h1 class="text-3xl font-bold text-gray-900">
                    {{ $isCashier ? 'Your Sales' : 'Sales Transactions' }}
                </h1>
                <p class="text-gray-600 mt-2">
                    {{ $isCashier ? 'View your sales history' : 'View all sales history' }}
                </p>
            </div>
            <x-button href="{{ route('app.sales.create') }}" variant="primary">
                <i class="fas fa-shopping-cart"></i> New Sale / POS
            </x-button>
        </div>
        
        <!-- Sales Table -->
        <x-card>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-b border-gray-200">
                        <tr class="bg-gray-50">
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Sale ID</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Customer</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Items</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Total Amount</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Payment Method</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($sales as $sale)
                            <tr class="border-b border-gray-200 hover:bg-gray-50">
                                <td class="py-3 px-4 text-gray-900 font-mono text-xs">{{ $sale->id }}</td>
                                <td class="py-3 px-4 text-gray-900">{{ $sale->customer?->name ?? 'Walk-in' }}</td>
                                <td class="py-3 px-4 text-gray-600">{{ $sale->items->sum('quantity') }} items</td>
                                <td class="py-3 px-4 text-gray-900 font-semibold">₱{{ number_format($sale->total_amount, 2) }}</td>
                                <td class="py-3 px-4 text-gray-600">{{ ucfirst($sale->payment_method) }}</td>
                                <td class="py-3 px-4 text-gray-600">{{ $sale->created_at->format('M d, Y H:i') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="py-8 text-center text-gray-500">
                                    No sales found. <a href="{{ route('app.sales.create') }}" class="text-green-600 hover:underline">Create one</a>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
        
        <!-- Pagination -->
        @if ($sales->hasPages())
            <div class="mt-6">
                {{ $sales->links() }}
            </div>
        @endif
    </div>
</x-layouts.app>

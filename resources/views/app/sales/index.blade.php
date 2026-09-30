<x-layouts.app>
    <div class="page-shell">
        @php
            $isCashier = auth()->user()->role === 'cashier';
        @endphp
        <!-- Page Header -->
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="page-heading">
                    {{ $isCashier ? 'Your Sales' : 'Sales Transactions' }}
                </h1>
                <p class="page-subheading">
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
                <table class="table-soft w-full">
                    <thead>
                        <tr>
                            <th>Sale ID</th>
                            <th>Customer</th>
                            <th>Items</th>
                            <th>Total Amount</th>
                            <th>Payment Method</th>
                            <th>Sold</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($sales as $sale)
                            <tr>
                                <td class="font-mono text-xs text-slate-900">{{ $sale->id }}</td>
                                <td class="text-slate-900">{{ $sale->customer?->name ?? 'Walk-in' }}</td>
                                <td class="text-slate-600">{{ $sale->items->sum('quantity') }} items</td>
                                <td class="font-semibold text-slate-900">₱{{ number_format($sale->total_amount, 2) }}</td>
                                <td class="text-slate-600">{{ ucfirst($sale->payment_method) }}</td>
                                <td class="text-slate-600">{{ $sale->saleTime()?->setTimezone(\App\Actions\Dashboard\BuildShopAdminDashboardSnapshot::TIME_ZONE)->format('M d, Y H:i') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="py-8 text-center text-slate-500">
                                    No sales found. <a href="{{ route('app.sales.create') }}" class="text-blue-600 hover:underline">Create one</a>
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

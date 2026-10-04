<x-layouts.app :fixed-viewport="true">
    <div class="mx-auto flex h-full min-h-0 w-full max-w-7xl flex-col gap-4">
        @php
            $isCashier = auth()->user()->role === 'cashier';
        @endphp
        <x-records-hero :eyebrow="$isCashier ? 'Cashier Sales' : 'Shop Admin Sales'"
                        :title="$isCashier ? 'Your Sales' : 'Sales Transactions'"
                        :description="$isCashier ? 'View your sales history and record a new transaction.' : 'Review transactions across the shop and keep sales moving.'"
                        :stats="[
                            ['label' => 'Transactions', 'value' => number_format($sales->total())],
                            ['label' => 'Sales Amount', 'value' => '₱'.number_format($salesTotalAmount, 2)],
                        ]">
            <x-slot:actions>
                <x-button href="{{ route('app.sales.create') }}" variant="primary">
                    <i class="fas fa-shopping-cart"></i> New Sale / POS
                </x-button>
            </x-slot:actions>
        </x-records-hero>

        <section class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm" aria-label="Sales transactions">
            @if ($sales->isEmpty())
                <div class="flex min-h-0 flex-1 flex-col items-center justify-center px-6 text-center">
                    <i class="fas fa-receipt text-2xl text-slate-400" aria-hidden="true"></i>
                    <h2 class="mt-3 text-base font-semibold text-slate-900">No sales recorded yet</h2>
                    <p class="mt-1 text-sm text-slate-500">Transactions will appear here after the first sale.</p>
                    <a href="{{ route('app.sales.create') }}" class="mt-4 text-sm font-semibold text-teal-700 hover:text-teal-900">Record a sale</a>
                </div>
            @else
            <div class="min-h-0 flex-1 overflow-auto">
                <table class="table-soft min-w-[760px] w-full">
                    <thead class="sticky top-0 z-10">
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
                        @foreach ($sales as $sale)
                            <tr>
                                <td class="font-mono text-xs text-slate-900">{{ $sale->id }}</td>
                                <td class="text-slate-900">{{ $sale->customer?->name ?? 'Walk-in' }}</td>
                                <td class="text-slate-600">{{ $sale->items->sum('quantity') }} items</td>
                                <td class="font-semibold text-slate-900">₱{{ number_format($sale->total_amount, 2) }}</td>
                                <td class="text-slate-600">{{ ucfirst($sale->payment_method) }}</td>
                                <td class="text-slate-600">{{ $sale->saleTime()?->setTimezone(\App\Actions\Dashboard\BuildShopAdminDashboardSnapshot::TIME_ZONE)->format('M d, Y H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
            <x-records-pagination :paginator="$sales" />
        </section>
    </div>
</x-layouts.app>

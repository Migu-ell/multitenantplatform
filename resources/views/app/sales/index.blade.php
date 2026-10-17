<x-layouts.app :fixed-viewport="true">
    <div class="mx-auto flex h-full min-h-0 w-full max-w-7xl flex-col gap-4">
        @php
            $isCashier = auth()->user()->role === 'cashier';
        @endphp
        <x-page-summary-hero page="sales" :eyebrow="$isCashier ? 'Cashier Sales' : 'Shop Admin Sales'"
                        :title="$isCashier ? 'Your Sales' : 'Sales Transactions'"
                        :description="$isCashier ? 'Review your sales and record a new one.' : 'Review sales recorded across the shop.'"
                        :stats="$pageSummary">
            <x-slot:actions>
                <x-button href="{{ route('app.sales.create') }}" variant="primary">
                    <i class="fas fa-shopping-cart"></i> New sale
                </x-button>
            </x-slot:actions>
        </x-page-summary-hero>

        <section class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm" aria-label="Sales transactions">
            <form method="GET" action="{{ route('app.sales.index') }}" role="search" class="flex shrink-0 flex-wrap items-end gap-3 border-b border-slate-200 px-4 py-3">
                <div class="w-full sm:w-auto sm:min-w-64">
                    <label for="sales-search" class="form-label">Customer, seller, or source ID</label>
                    <input id="sales-search" name="q" type="search" value="{{ $search }}" maxlength="100" class="form-control w-full" placeholder="Search sales">
                </div>
                <x-list-sort id="sales-sort" :value="$sort" />
                <input type="hidden" name="per_page" value="{{ $sales->perPage() }}">
                <button type="submit" class="btn-secondary">Apply filters</button>
                @if ($search !== '' || $sort !== 'newest')<a href="{{ route('app.sales.index') }}" class="btn-ghost">Clear</a>@endif
            </form>
            @if ($sales->isEmpty())
                <div class="flex min-h-0 flex-1 flex-col items-center justify-center px-6 text-center">
                    <i class="fas fa-receipt text-2xl text-slate-400" aria-hidden="true"></i>
                    <h2 class="mt-3 text-base font-semibold text-slate-900">No sales recorded yet</h2>
                    <p class="mt-1 text-sm text-slate-500">Record a sale to see it here.</p>
                    <a href="{{ route('app.sales.create') }}" class="mt-4 text-sm font-semibold text-teal-700 hover:text-teal-900">Record a sale</a>
                </div>
            @else
            <div class="min-h-0 flex-1 overflow-auto">
                <table class="table-soft min-w-[760px] w-full">
                    <thead class="sticky top-0 z-10">
                        <tr>
                            <th>Order reference</th>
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
                                <td class="whitespace-nowrap text-xs font-semibold text-slate-900">
                                    {{ $sale->order_reference }}
                                    @if ($sale->historicalSale)
                                        <span class="mt-1 block font-normal text-slate-500">Imported #{{ $sale->historicalSale->source_sale_id }}</span>
                                    @endif
                                </td>
                                <td class="text-slate-900">
                                    @if ($sale->historicalSale)
                                        Imported summary
                                        <span class="mt-1 block text-xs text-slate-500">Seller: {{ $sale->historicalSale->financials['cashier_name'] ?? 'Not recorded' }}</span>
                                    @else
                                        {{ $sale->purchaser_name ?? $sale->customer?->name ?? 'Walk-in' }}
                                    @endif
                                </td>
                                <td class="text-slate-600">{{ $sale->historicalSale ? 'Not itemized' : $sale->items->sum('quantity').' items' }}</td>
                                <td class="font-semibold text-slate-900">₱{{ number_format($sale->total_amount, 2) }}</td>
                                <td class="text-slate-600">{{ $sale->payment_method ? ucfirst($sale->payment_method) : 'Not recorded' }}</td>
                                <td class="text-slate-600">{{ $sale->saleTime()?->setTimezone(\App\Actions\Dashboard\BuildShopAdminDashboardSnapshot::TIME_ZONE)->format('M d, Y H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
            @if ($salesRefundAmount > 0)
                <p class="shrink-0 border-t border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700">
                    Recorded cash refunds: <strong>₱{{ number_format($salesRefundAmount, 2) }}</strong>.
                    Sales less refunds: <strong>₱{{ number_format($salesTotalAmount - $salesRefundAmount, 2) }}</strong>.
                    Original receipt amounts are retained above.
                </p>
            @endif
            <x-records-pagination :paginator="$sales" />
        </section>
    </div>
</x-layouts.app>

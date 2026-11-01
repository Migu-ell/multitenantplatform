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
                @unless ($isCashier)
                    <x-mobile-actions id="sales-secondary-actions">
                    <x-button href="{{ route('app.sales.reports.index') }}" variant="secondary">Sales reports</x-button>
                    </x-mobile-actions>
                @endunless
                <x-button href="{{ route('app.sales.create') }}" variant="primary">
                    <i class="fas fa-shopping-cart"></i> New sale
                </x-button>
            </x-slot:actions>
        </x-page-summary-hero>

        <x-active-filters :clear-url="route('app.sales.index')" />
        <section class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm" aria-label="Sales transactions">
            <form method="GET" action="{{ route('app.sales.index') }}" role="search" class="flex shrink-0 flex-wrap items-end gap-3 border-b border-slate-200 px-4 py-3">
                <div class="w-full sm:w-auto sm:min-w-64">
                    <label for="sales-search" class="form-label">Search transactions</label>
                    <input id="sales-search" name="q" type="search" value="{{ $search }}" maxlength="100" class="form-control w-full" placeholder="Order ref, customer or item">
                </div>
                <x-list-sort id="sales-sort" :value="$sort" />
                <input type="hidden" name="per_page" value="{{ $sales->perPage() }}">
                <button type="submit" class="btn-secondary">Apply filters</button>
                @if ($search !== '' || $sort !== 'newest')<a href="{{ route('app.sales.index') }}" class="btn-ghost">Clear</a>@endif
            </form>
            @if ($sales->isEmpty())
                <div class="flex min-h-0 flex-1 flex-col items-center justify-center px-6 text-center">
                    <i class="fas fa-receipt text-2xl text-slate-400" aria-hidden="true"></i>
                    <h2 class="mt-3 text-base font-semibold text-slate-900">{{ $search !== '' ? 'No matching transactions' : 'No sales recorded yet' }}</h2>
                    <p class="mt-1 text-sm text-slate-500">{{ $search !== '' ? 'Try another order reference, customer, or product/service.' : 'Record a sale to see it here.' }}</p>
                    <a href="{{ route('app.sales.create') }}" class="mt-4 text-sm font-semibold text-teal-700 hover:text-teal-900">Record a sale</a>
                </div>
            @else
            <div class="min-h-0 flex-1 overflow-auto" tabindex="0" role="region" aria-label="Sales transaction rows">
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
                            <tr x-data class="cursor-pointer hover:bg-slate-50 focus-within:bg-slate-50"
                                x-on:click="if (! $event.target.closest('a, button')) { const trigger = $el.querySelector('[data-sale-details]'); trigger.focus({ preventScroll: true }); trigger.click(); }">
                                <td class="whitespace-nowrap text-xs font-semibold text-slate-900">
                                    <button type="button" data-sale-details
                                            aria-label="View transaction {{ $sale->order_reference }}"
                                            aria-haspopup="dialog" aria-controls="modal-sale-details-{{ $sale->id }}"
                                            x-on:click.stop="$dispatch('open-modal', 'sale-details-{{ $sale->id }}')"
                                            class="inline-flex min-h-11 items-center rounded text-left font-semibold text-teal-700 underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">
                                        {{ $sale->order_reference }}
                                    </button>
                                </td>
                                <td class="text-slate-900">{{ $sale->purchaser_name ?? $sale->customer?->name ?? 'Walk-in' }}</td>
                                <td class="text-slate-600">{{ $sale->items->sum('quantity') > 0 ? $sale->items->sum('quantity').' items' : 'Not recorded' }}</td>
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
        @foreach ($sales as $sale)
            <x-sales-transaction-details :sale="$sale" />
        @endforeach
    </div>
</x-layouts.app>

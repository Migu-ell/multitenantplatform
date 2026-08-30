<x-layouts.app title="{{ auth()->user()->role === 'cashier' ? 'My sales' : 'Sales transactions' }}">
    @php
        $isCashier = auth()->user()->role === 'cashier';
    @endphp

    <div class="page-shell">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="page-heading">
                    {{ $isCashier ? 'My sales' : 'Sales transactions' }}
                </h1>
                <p class="page-subheading">
                    {{ $isCashier
                        ? 'Review the completed sales recorded under your cashier account.'
                        : 'Review completed sales recorded across your shop.' }}
                </p>
            </div>

            <x-button
                href="{{ route('app.sales.create') }}"
                variant="primary"
                class="w-full sm:w-auto"
            >
                <x-lucide name="receipt" class="h-5 w-5" />
                Start new sale
            </x-button>
        </header>

        @if ($sales->count() > 0)
            <section class="space-y-3" aria-labelledby="sales-history-heading">
                <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h2 id="sales-history-heading" class="section-heading">Sales history</h2>
                        <p class="section-description">
                            {{ $isCashier ? 'Only sales handled by you are shown.' : 'All shop sales are shown, newest first.' }}
                        </p>
                    </div>

                    <p class="text-app-body-sm text-ink-muted">
                        Showing {{ number_format($sales->firstItem()) }}–{{ number_format($sales->lastItem()) }}
                        of {{ number_format($sales->total()) }}
                    </p>
                </div>

                <div class="space-y-3 md:hidden">
                    @foreach ($sales as $sale)
                        <article class="rounded-surface border border-divider bg-surface p-4">
                            <div class="flex items-start justify-between gap-4">
                                <div class="min-w-0">
                                    <h3 class="break-words text-app-label text-ink">
                                        {{ $sale->customer?->name ?? 'Walk-in customer' }}
                                    </h3>
                                    <p class="mt-1 text-app-body-sm text-ink-muted">Sale #{{ $sale->id }}</p>
                                </div>
                                <p class="data-value shrink-0 text-app-title text-ink">
                                    ₱{{ number_format($sale->total_amount, 2) }}
                                </p>
                            </div>

                            <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-3 text-app-body-sm">
                                <div>
                                    <dt class="text-ink-muted">Item quantity</dt>
                                    <dd class="mt-0.5 font-medium text-ink">
                                        {{ number_format($sale->items->sum('quantity')) }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-ink-muted">Payment</dt>
                                    <dd class="mt-0.5 font-medium text-ink">
                                        {{ ucfirst($sale->payment_method ?? 'cash') }}
                                    </dd>
                                </div>
                                <div class="col-span-2">
                                    <dt class="text-ink-muted">Recorded</dt>
                                    <dd class="mt-0.5 font-medium text-ink">
                                        <time datetime="{{ $sale->created_at->toIso8601String() }}">
                                            {{ $sale->created_at->format('M d, Y · h:i A') }}
                                        </time>
                                    </dd>
                                </div>
                            </dl>
                        </article>
                    @endforeach
                </div>

                <div class="hidden overflow-hidden rounded-surface border border-divider bg-surface md:block">
                    <table class="table-soft table-fixed">
                        <caption class="sr-only">
                            Sales with customer, item quantity, total, payment method, and date
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col" class="w-[11%]">Sale</th>
                                <th scope="col" class="w-[25%]">Customer</th>
                                <th scope="col" class="w-[11%]">Items</th>
                                <th scope="col" class="w-[18%] text-right">Total</th>
                                <th scope="col" class="w-[15%]">Payment</th>
                                <th scope="col" class="w-[20%]">Recorded</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sales as $sale)
                                <tr>
                                    <td class="font-medium">#{{ $sale->id }}</td>
                                    <td class="break-words font-medium">
                                        {{ $sale->customer?->name ?? 'Walk-in customer' }}
                                    </td>
                                    <td class="tabular-data">
                                        {{ number_format($sale->items->sum('quantity')) }}
                                    </td>
                                    <td class="numeric-cell font-semibold">
                                        ₱{{ number_format($sale->total_amount, 2) }}
                                    </td>
                                    <td>{{ ucfirst($sale->payment_method ?? 'cash') }}</td>
                                    <td>
                                        <time datetime="{{ $sale->created_at->toIso8601String() }}">
                                            <span class="block">{{ $sale->created_at->format('M d, Y') }}</span>
                                            <span class="block text-ink-muted">{{ $sale->created_at->format('h:i A') }}</span>
                                        </time>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            @if ($sales->hasPages())
                <nav
                    class="flex flex-col gap-3 border-t border-divider pt-4 sm:flex-row sm:items-center sm:justify-between"
                    aria-label="Sales history pagination"
                >
                    <p class="text-center text-app-body-sm text-ink-muted sm:text-left">
                        Page {{ number_format($sales->currentPage()) }} of {{ number_format($sales->lastPage()) }}
                    </p>

                    <div class="grid grid-cols-2 gap-3 sm:flex">
                        @if ($sales->onFirstPage())
                            <span
                                class="inline-flex min-h-control items-center justify-center rounded-control border border-divider bg-disabled px-4 text-app-label text-disabled-ink"
                                aria-disabled="true"
                            >
                                Previous
                            </span>
                        @else
                            <a href="{{ $sales->previousPageUrl() }}" class="btn-secondary">
                                Previous
                            </a>
                        @endif

                        @if ($sales->hasMorePages())
                            <a href="{{ $sales->nextPageUrl() }}" class="btn-primary">
                                Next
                            </a>
                        @else
                            <span
                                class="inline-flex min-h-control items-center justify-center rounded-control border border-divider bg-disabled px-4 text-app-label text-disabled-ink"
                                aria-disabled="true"
                            >
                                Next
                            </span>
                        @endif
                    </div>
                </nav>
            @endif
        @else
            <section class="empty-state" aria-labelledby="empty-sales-title">
                <x-lucide name="receipt" class="mx-auto h-8 w-8 text-ink-muted" />
                <h2 id="empty-sales-title" class="empty-state-title mt-3">No sales recorded yet</h2>
                <p class="empty-state-copy">
                    {{ $isCashier
                        ? 'Complete your first checkout to begin your cashier sales history.'
                        : 'Complete the shop’s first checkout to begin the sales history.' }}
                </p>
                <div class="mt-5">
                    <x-button href="{{ route('app.sales.create') }}" variant="primary">
                        Start new sale
                    </x-button>
                </div>
            </section>
        @endif
    </div>
</x-layouts.app>

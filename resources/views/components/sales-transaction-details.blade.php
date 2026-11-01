@props(['sale'])

@php
    $modalName = 'sale-details-'.$sale->id;
    $titleId = $modalName.'-title';
@endphp

<x-modal :name="$modalName" :labelledby="$titleId" maxWidth="2xl">
    <header class="border-b border-slate-200 px-5 py-5 pr-16 sm:px-6 sm:pr-16">
        <h2 id="{{ $titleId }}" tabindex="-1" data-modal-primary class="text-lg font-semibold text-slate-900 outline-none">Transaction details</h2>
        <p class="mt-1 break-all text-sm text-slate-600">{{ $sale->order_reference }}</p>
    </header>

    <div class="space-y-6 px-5 py-5 sm:px-6">
        <dl class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
            <div class="min-w-0">
                <dt class="text-slate-600">Customer</dt>
                <dd class="mt-1 break-words font-medium text-slate-900">{{ $sale->purchaser_name ?? $sale->customer?->name ?? 'Walk-in' }}</dd>
            </div>
            <div>
                <dt class="text-slate-600">Transaction Date</dt>
                <dd class="mt-1 font-medium text-slate-900">{{ $sale->saleTime()?->setTimezone('Asia/Manila')->format('M j, Y g:i A') ?? 'Not recorded' }}</dd>
            </div>
            <div>
                <dt class="text-slate-600">Payment method</dt>
                <dd class="mt-1 font-medium text-slate-900">{{ $sale->payment_method ? ucfirst($sale->payment_method) : 'Not recorded' }}</dd>
            </div>
        </dl>

        <section aria-labelledby="{{ $modalName }}-items-title">
            <h3 id="{{ $modalName }}-items-title" class="mb-3 text-sm font-semibold text-slate-900">Product/Service</h3>
            @if ($sale->items->isEmpty())
                <p class="border-y border-slate-200 py-4 text-sm text-slate-600">Item details were not recorded for this transaction.</p>
            @else
                <table class="hidden w-full table-fixed text-sm sm:table">
                    <caption class="sr-only">Product/Service in {{ $sale->order_reference }}</caption>
                    <thead class="border-y border-slate-200 bg-slate-50 text-left text-xs text-slate-600">
                        <tr>
                            <th scope="col" class="w-[40%] px-3 py-3 font-medium">Product/Service</th>
                            <th scope="col" class="w-[12%] px-2 py-3 text-right font-medium">Qty</th>
                            <th scope="col" class="w-[24%] px-2 py-3 text-right font-medium">Unit price</th>
                            <th scope="col" class="w-[24%] px-3 py-3 text-right font-medium">Line total</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 border-b border-slate-200">
                        @foreach ($sale->items as $item)
                            <tr class="align-top">
                                <td class="break-words px-3 py-3 font-medium text-slate-900">{{ $item->name }}@if ($item->uom)<span class="mt-1 block text-xs font-normal text-slate-500">{{ $item->uom }}</span>@endif</td>
                                <td class="break-all px-2 py-3 text-right tabular-nums text-slate-700">{{ $item->quantity }}</td>
                                <td class="break-all px-2 py-3 text-right tabular-nums text-slate-700">₱{{ number_format((float) $item->unit_price, 2) }}</td>
                                <td class="break-all px-3 py-3 text-right font-semibold tabular-nums text-slate-900">₱{{ number_format((float) $item->line_total, 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <ul class="divide-y divide-slate-200 border-y border-slate-200 sm:hidden" aria-label="Product/Service">
                    @foreach ($sale->items as $item)
                        <li class="py-4">
                            <p class="break-words text-sm font-semibold text-slate-900">{{ $item->name }}</p>
                            @if ($item->uom)<p class="mt-1 break-words text-xs text-slate-500">{{ $item->uom }}</p>@endif
                            <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                                <div><dt class="text-xs text-slate-600">Quantity</dt><dd class="mt-1 break-all tabular-nums text-slate-900">{{ $item->quantity }}</dd></div>
                                <div><dt class="text-xs text-slate-600">Unit price</dt><dd class="mt-1 break-all tabular-nums text-slate-900">₱{{ number_format((float) $item->unit_price, 2) }}</dd></div>
                                <div class="col-span-2 flex items-baseline justify-between gap-4"><dt class="text-slate-600">Line total</dt><dd class="break-all text-right font-semibold tabular-nums text-slate-900">₱{{ number_format((float) $item->line_total, 2) }}</dd></div>
                            </dl>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <dl class="ml-auto max-w-sm space-y-2 text-sm">
            <div class="flex justify-between gap-4"><dt class="text-slate-600">Subtotal</dt><dd class="break-all text-right tabular-nums text-slate-900">₱{{ number_format((float) $sale->subtotal, 2) }}</dd></div>
            @if ((float) $sale->discount_amount > 0)<div class="flex justify-between gap-4"><dt class="text-slate-600">Discount</dt><dd class="break-all text-right tabular-nums text-slate-900">-₱{{ number_format((float) $sale->discount_amount, 2) }}</dd></div>@endif
            @if ((float) $sale->labor_amount > 0)<div class="flex justify-between gap-4"><dt class="text-slate-600">Labor charge</dt><dd class="break-all text-right tabular-nums text-slate-900">₱{{ number_format((float) $sale->labor_amount, 2) }}</dd></div>@endif
            @if ((float) $sale->vat_amount > 0)<div class="flex justify-between gap-4"><dt class="text-slate-600">Historical tax</dt><dd class="break-all text-right tabular-nums text-slate-900">₱{{ number_format((float) $sale->vat_amount, 2) }}</dd></div>@endif
            <div class="flex justify-between gap-4 border-t border-slate-200 pt-3 text-base font-semibold text-slate-900"><dt>Total</dt><dd class="break-all text-right tabular-nums">₱{{ number_format((float) $sale->total_amount, 2) }}</dd></div>
        </dl>
    </div>

    <footer class="sticky bottom-0 flex flex-wrap items-center justify-end gap-4 border-t border-slate-200 bg-surface px-5 py-4 sm:px-6">
        <a href="{{ route('app.sales.receipt', $sale) }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-teal-700 underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">View receipt</a>
        <x-button type="button" variant="secondary" x-on:click="$dispatch('close')">Close</x-button>
    </footer>
</x-modal>

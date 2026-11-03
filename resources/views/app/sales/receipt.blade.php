<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Receipt {{ $sale->order_reference }}</title>
    <x-authenticated-page />
    @vite(['resources/css/app.css', 'resources/js/authenticated-print.js'])
    <style>
        @page { size: A4; margin: 14mm; }
        .receipt-items td { overflow-wrap: anywhere; }
        @media screen and (max-width: 639px) {
            .receipt-items, .receipt-items tbody { display: block; }
            .receipt-items thead { display: none; }
            .receipt-items tr { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); column-gap: 1rem; padding: .75rem 0; }
            .receipt-items td { padding: .25rem 0; }
            .receipt-items td:first-child, .receipt-items td:nth-child(2) { grid-column: 1 / -1; text-align: left; }
            .receipt-items td[data-label]::before { content: attr(data-label); display: block; color: #475569; font-size: .75rem; font-weight: 400; }
        }
        @media print {
            .print-controls { display: none; }
            body { color: #000; background: #fff; }
            main { max-width: none; padding: 0; }
            thead { display: table-header-group; }
            tr, .receipt-totals { break-inside: avoid; }
        }
    </style>
</head>
<body class="bg-white text-slate-900">
    <main class="mx-auto max-w-3xl p-6 sm:p-8">
        <div class="print-controls mb-6 flex flex-wrap items-center gap-3">
            <a href="{{ route('app.sales.receipt.pdf', $sale) }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-slate-300 px-4 py-2 font-semibold hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">Preview / print PDF<span class="sr-only"> (opens in a new tab)</span></a>
            <a href="{{ route('app.sales.index') }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-teal-700 underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">Back to sales</a>
            <p class="w-full text-sm text-slate-600">Opens a PDF preview. Print or save a copy from the viewer.</p>
        </div>

        <header class="mb-7 flex flex-wrap items-start justify-between gap-5 border-b border-slate-300 pb-5">
            <div class="min-w-0">
                <p class="break-words text-2xl font-bold">{{ $shop->shop_name }}</p>
                @if ($shop->business_address)<p class="mt-1 whitespace-pre-line break-words text-sm text-slate-700">{{ $shop->business_address }}</p>@endif
                @if ($shop->phone_number)<p class="mt-1 break-words text-sm text-slate-700">Contact: {{ $shop->phone_number }}</p>@endif
                @if ($shop->email)<p class="mt-1 break-all text-sm text-slate-700">{{ $shop->email }}</p>@endif
            </div>
            <h1 class="text-lg font-semibold uppercase tracking-wide text-slate-700">Sales receipt</h1>
        </header>

        <dl class="mb-6 grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
            <div class="min-w-0"><dt class="font-semibold text-slate-600">Order reference</dt><dd class="break-all font-semibold">{{ $sale->order_reference }}</dd></div>
            <div><dt class="font-semibold text-slate-600">Purchased</dt><dd>{{ $sale->saleTime()?->setTimezone('Asia/Manila')->format('M j, Y g:i A') }} (Manila)</dd></div>
            <div class="min-w-0"><dt class="font-semibold text-slate-600">Customer</dt><dd class="break-words">{{ $sale->purchaser_name ?: 'Walk-in' }}</dd></div>
            @if ($sale->cashier)<div class="min-w-0"><dt class="font-semibold text-slate-600">Recorded by</dt><dd class="break-words">{{ $sale->cashier->name }}</dd></div>@endif
        </dl>

        <table class="receipt-items w-full table-fixed text-sm">
            <thead>
                <tr class="border-y border-slate-300 text-left">
                    <th scope="col" class="w-[42%] py-3 pr-2">Item</th>
                    <th scope="col" class="w-[12%] py-3 text-right">Qty</th>
                    <th scope="col" class="w-[22%] py-3 text-right">Unit price</th>
                    <th scope="col" class="w-[24%] py-3 text-right">Amount</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($sale->items as $item)
                    <tr class="border-b border-slate-200 align-top">
                        <td class="break-words py-3 pr-2">{{ $item->name }}@if ($item->uom)<span class="block text-slate-600">{{ $item->uom }}</span>@endif</td>
                        <td data-label="Quantity" class="py-3 text-right tabular-nums">{{ $item->quantity }}</td>
                        <td data-label="Unit price" class="py-3 text-right tabular-nums">₱{{ number_format((float) $item->unit_price, 2) }}</td>
                        <td data-label="Amount" class="py-3 text-right font-medium tabular-nums">₱{{ number_format((float) $item->line_total, 2) }}</td>
                    </tr>
                @empty
                    <tr class="border-b border-slate-200">
                        <td colspan="4" class="py-4 text-slate-600">Item details were not recorded for this transaction.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <dl class="receipt-totals ml-auto mt-6 max-w-sm space-y-2 text-sm">
            <div class="flex justify-between gap-5"><dt>Items subtotal</dt><dd class="text-right tabular-nums">₱{{ number_format((float) $sale->subtotal, 2) }}</dd></div>
            <div class="flex justify-between gap-5"><dt>Discount applied</dt><dd class="text-right tabular-nums">₱{{ number_format((float) $sale->discount_amount, 2) }}</dd></div>
            @if ((float) $sale->labor_amount !== 0.0)<div class="flex justify-between gap-5"><dt>Labor charge</dt><dd class="text-right tabular-nums">₱{{ number_format((float) $sale->labor_amount, 2) }}</dd></div>@endif
            @if ((float) $sale->vat_amount !== 0.0)<div class="flex justify-between gap-5"><dt>Historical tax</dt><dd class="text-right tabular-nums">₱{{ number_format((float) $sale->vat_amount, 2) }}</dd></div>@endif
            <div class="flex justify-between gap-5 border-t border-slate-300 pt-3 text-lg font-bold"><dt>Total</dt><dd class="text-right tabular-nums">₱{{ number_format((float) $sale->total_amount, 2) }}</dd></div>
            <div class="flex justify-between gap-5"><dt>Payment method</dt><dd class="text-right">{{ $sale->payment_method ? ucfirst($sale->payment_method) : 'Not recorded' }}</dd></div>
            <div class="flex justify-between gap-5"><dt>Amount received</dt><dd class="text-right tabular-nums">₱{{ number_format((float) $sale->amount_paid, 2) }}</dd></div>
            <div class="flex justify-between gap-5"><dt>Change</dt><dd class="text-right tabular-nums">₱{{ number_format((float) $sale->change_amount, 2) }}</dd></div>
        </dl>
    </main>
</body>
</html>

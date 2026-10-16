<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quotation {{ $quotation->quote_no }}</title>
    @vite(['resources/css/app.css'])
    <style>
        @page { margin: 14mm; }
        @media print {
            .print-controls { display: none; }
            body { color: #000; background: #fff; }
            main { max-width: none; padding: 0; }
            tr { break-inside: avoid; }
        }
    </style>
</head>
<body class="bg-white text-slate-900">
    <main class="mx-auto max-w-3xl p-6 sm:p-8">
        <div class="print-controls mb-6 flex items-center gap-4">
            <button type="button" onclick="window.print()" class="rounded-lg border border-slate-300 px-4 py-2 font-semibold hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">Print quotation</button>
            <span class="text-sm text-slate-600">Review the details before printing.</span>
        </div>
        <header class="mb-7 flex flex-wrap items-start justify-between gap-5 border-b border-slate-300 pb-5">
            <div class="min-w-0">
                <p class="text-2xl font-bold text-slate-900">{{ $shop->shop_name }}</p>
                @if($shop->business_address)<p class="mt-1 whitespace-pre-line text-sm text-slate-700">{{ $shop->business_address }}</p>@endif
                @if($shop->phone_number)<p class="mt-1 text-sm text-slate-700">Contact: {{ $shop->phone_number }}</p>@endif
                @if($shop->email)<p class="mt-1 break-all text-sm text-slate-700">{{ $shop->email }}</p>@endif
            </div>
            <p class="text-lg font-semibold uppercase tracking-wide text-slate-700">Quotation</p>
        </header>
        @include('app.quotations._snapshot')
        @if((bool) $shop->getAttribute('quotation_platform_credit'))
            <footer class="mt-8 border-t border-slate-200 pt-3 text-center text-xs text-slate-500">Prepared with MTP · Multi Tenant Platform</footer>
        @endif
    </main>
</body>
</html>

<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quotation {{ $quotation->quote_no }}</title>
    <x-authenticated-page />
    @vite(['resources/css/app.css', 'resources/js/authenticated-print.js'])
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
        <div class="print-controls mb-6 flex flex-wrap items-center gap-4">
            <a href="{{ route('app.quotations.pdf', $quotation) }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-slate-300 px-4 py-2 font-semibold hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">Preview / print PDF<span class="sr-only"> (opens in a new tab)</span></a>
            <a href="{{ route('app.quotations.show', $quotation) }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-teal-700 underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">Back to quotation</a>
            <p class="w-full text-sm text-slate-600">Opens a PDF preview. Print or save a copy from the viewer.</p>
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
    </main>
</body>
</html>

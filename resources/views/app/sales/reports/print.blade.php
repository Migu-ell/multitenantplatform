<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sales report · {{ $period->label() }}</title>
    <x-authenticated-page />
    @vite(['resources/css/app.css', 'resources/js/authenticated-print.js'])
    <style>
        @page { size: A4; margin: 14mm; }
        .report-table { table-layout: fixed; }
        .report-table th, .report-table td { overflow-wrap: anywhere; }
        .report-table .money { white-space: nowrap; font-size: 10px; font-variant-numeric: tabular-nums; }
        @media print {
            .print-controls { display: none; }
            body { color: #000; background: #fff; }
            main { max-width: none; padding: 0; }
            thead { display: table-header-group; }
            tr { break-inside: avoid; }
            .report-totals { grid-template-columns: repeat({{ $includeRefunds ? 3 : 1 }}, minmax(0, 1fr)); }
        }
    </style>
</head>
<body class="bg-white text-slate-900">
<main class="mx-auto max-w-4xl p-6 sm:p-8">
    <div class="print-controls mb-6 flex flex-wrap items-center gap-3">
        <button type="button" onclick="window.print()" class="min-h-11 rounded-lg border border-slate-300 px-4 py-2 font-semibold hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">Print / Save as PDF</button>
        <a href="{{ route('app.sales.reports.index', $reportQuery) }}" class="inline-flex min-h-11 items-center px-3 py-2 text-sm font-semibold text-teal-700 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">Back to report</a>
    </div>
    <header class="flex flex-wrap items-start justify-between gap-5 border-b border-slate-300 pb-5">
        <div class="min-w-0"><p class="break-words text-2xl font-bold">{{ $shop->shop_name }}</p><p class="mt-1 text-sm text-slate-600">Sales report · {{ $period->label() }} · Asia/Manila</p><p class="text-sm text-slate-600">{{ $includeRefunds ? 'With cash refunds' : 'Sales only' }} · Generated {{ $generatedAt->format('M j, Y H:i') }}</p></div>
        <h1 class="text-lg font-semibold uppercase tracking-wide text-slate-700">Sales summary</h1>
    </header>
    <dl class="report-totals my-6 grid gap-3 text-sm tabular-nums {{ $includeRefunds ? 'sm:grid-cols-3' : '' }}">
        <div><dt class="text-slate-600">Sales ({{ number_format($summary['total']['sales_count']) }})</dt><dd class="mt-1 font-bold">₱{{ number_format((float) $summary['total']['sales'], 2) }}</dd></div>
        @if ($includeRefunds)
        <div><dt class="text-slate-600">Cash refunds ({{ $summary['total']['refund_count'] }})</dt><dd class="mt-1 font-bold">₱{{ number_format((float) $summary['total']['refund'], 2) }}</dd></div>
        <div><dt class="text-slate-600">After refunds</dt><dd class="mt-1 font-bold">₱{{ number_format((float) $summary['total']['less_refunds'], 2) }}</dd></div>
        @endif
    </dl>
    <p class="mb-5 text-xs text-slate-600">@if ($includeRefunds)Cash refunds are completed Warranty &amp; RMA refunds, grouped by completion date. @endif Costs and expenses are excluded.</p>
    @if ($summary['total']['sales_count'] === 0 && $summary['total']['refund_count'] === 0)
        <p class="mb-4 border border-slate-200 p-3 text-sm text-slate-600">{{ $includeRefunds ? 'No sales or cash refunds in this period.' : 'No sales in this period.' }}</p>
    @endif
    <table class="report-table w-full border-collapse text-left text-xs">
        @if ($period->unit === 'day')
            @if ($includeRefunds)
                <colgroup><col style="width:14%"><col style="width:8%"><col style="width:24%"><col style="width:22%"><col style="width:16%"><col style="width:16%"></colgroup>
            @else
                <colgroup><col style="width:16%"><col style="width:30%"><col style="width:34%"><col style="width:20%"></colgroup>
            @endif
        @endif
        <thead><tr class="border-y border-slate-400">
            @if ($period->unit === 'day')
                <th class="py-2 pr-2">Time (Manila)</th>@if ($includeRefunds)<th class="py-2 pr-2">Event</th>@endif<th class="py-2 pr-2">Order</th><th class="py-2 pr-2">Customer</th><th class="py-2 pr-2">Sale amount</th>@if ($includeRefunds)<th class="py-2">Refund</th>@endif
            @else
                <th class="py-2 pr-2">{{ $period->unit === 'year' ? 'Month' : 'Day' }}</th><th class="py-2 pr-2">Transactions</th>@if ($includeRefunds)<th class="py-2 pr-2">Refunds</th>@endif<th class="py-2 pr-2">Sales</th>@if ($includeRefunds)<th class="py-2 pr-2">Cash refunds</th><th class="py-2">After refunds</th>@endif
            @endif
        </tr></thead>
        <tbody>
            @if ($period->unit === 'day')
                @forelse ($events as $event)
                    <tr class="border-b border-slate-200 align-top"><td class="py-2 pr-2">{{ substr($event['time'], 11) }}</td>@if ($includeRefunds)<td class="py-2 pr-2">{{ ucfirst($event['type']) }}</td>@endif<td class="py-2 pr-2">{{ $event['reference'] }}</td><td class="py-2 pr-2">{{ $event['customer'] }}</td><td class="money py-2 pr-2">{{ $event['sale_amount'] === null ? '—' : '₱'.number_format((float) $event['sale_amount'], 2) }}</td>@if ($includeRefunds)<td class="money py-2">{{ $event['refund_amount'] === null ? '—' : '₱'.number_format((float) $event['refund_amount'], 2) }}</td>@endif</tr>
                @empty
                    <tr><td colspan="{{ $includeRefunds ? 6 : 4 }}" class="py-5 text-center text-slate-600">{{ $includeRefunds ? 'No sales or cash refunds in this period.' : 'No sales in this period.' }}</td></tr>
                @endforelse
            @else
                @foreach ($summary['buckets'] as $bucket)
                    <tr class="border-b border-slate-200"><td class="py-2 pr-2">{{ $bucket['label'] }}</td><td class="py-2 pr-2">{{ number_format($bucket['sales_count']) }}</td>@if ($includeRefunds)<td class="py-2 pr-2">{{ number_format($bucket['refund_count']) }}</td>@endif<td class="py-2 pr-2">₱{{ number_format((float) $bucket['sales'], 2) }}</td>@if ($includeRefunds)<td class="py-2 pr-2">₱{{ number_format((float) $bucket['refund'], 2) }}</td><td class="py-2">₱{{ number_format((float) $bucket['less_refunds'], 2) }}</td>@endif</tr>
                @endforeach
            @endif
        </tbody>
    </table>
</main>
</body>
</html>

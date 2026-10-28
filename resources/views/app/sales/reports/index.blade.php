<x-layouts.app>
    <div class="mx-auto w-full max-w-7xl space-y-5 pb-8">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold text-slate-900">Sales reports</h1>
            </div>
            <a href="{{ route('app.sales.index') }}" class="btn-ghost">Back to Sales</a>
        </header>

        <form method="GET" action="{{ route('app.sales.reports.index') }}" class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm" x-data="{ period: @js(old('period', $period->unit)) }">
            <div class="flex flex-wrap items-end gap-3">
                <div class="min-w-40">
                    <label for="report-period" class="form-label">Report period</label>
                    <select id="report-period" name="period" x-model="period" class="form-control w-full">
                        <option value="day">Day</option><option value="month">Month</option><option value="year">Year</option>
                    </select>
                </div>
                <div x-show="period === 'day'" class="min-w-48">
                    <label for="report-date" class="form-label">Date in Manila</label>
                    <input id="report-date" type="date" name="date" value="{{ old('date', request('date', now('Asia/Manila')->format('Y-m-d'))) }}" :disabled="period !== 'day'" class="form-control w-full">
                </div>
                <div x-show="period === 'month'" x-cloak class="min-w-48">
                    <label for="report-month" class="form-label">Month in Manila</label>
                    <input id="report-month" type="month" name="month" value="{{ old('month', request('month', now('Asia/Manila')->format('Y-m'))) }}" :disabled="period !== 'month'" class="form-control w-full">
                </div>
                <div x-show="period === 'year'" x-cloak class="min-w-40">
                    <label for="report-year" class="form-label">Year in Manila</label>
                    <input id="report-year" type="number" min="2000" max="2100" step="1" name="year" value="{{ old('year', request('year', now('Asia/Manila')->format('Y'))) }}" :disabled="period !== 'year'" class="form-control w-full">
                </div>
                <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 text-sm font-medium text-slate-700">
                    <input type="checkbox" name="include_refunds" value="1" @checked(old('include_refunds', $includeRefunds)) class="h-4 w-4 rounded border-slate-300 text-teal-700 focus:ring-teal-700">
                    Include cash refunds
                </label>
                <button type="submit" class="btn-primary">View report</button>
            </div>
            @if ($errors->any())<p role="alert" class="mt-3 text-sm text-red-700">{{ $errors->first() }}</p>@endif
        </form>

        @if (! $errors->any())
        <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm" aria-labelledby="report-title">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 id="report-title" class="text-lg font-semibold text-slate-900">{{ $period->label() }}</h2>
                    <p class="text-sm text-slate-600">{{ $shop->shop_name }} · Asia/Manila · {{ $includeRefunds ? 'With cash refunds' : 'Sales only' }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a class="btn-secondary" href="{{ route('app.sales.reports.print', $reportQuery) }}" target="_blank" rel="noopener">Print / Save as PDF</a>
                    <a class="btn-secondary" href="{{ route('app.sales.reports.csv', $reportQuery) }}">Export CSV</a>
                </div>
            </div>
            <dl class="mt-5 flex flex-wrap gap-x-10 gap-y-4 border-t border-slate-200 pt-4 tabular-nums">
                <div><dt class="text-sm text-slate-600">Sales ({{ number_format($summary['total']['sales_count']) }})</dt><dd class="mt-1 text-xl font-bold text-slate-900">₱{{ number_format((float) $summary['total']['sales'], 2) }}</dd></div>
                @if ($includeRefunds)
                    <div><dt class="text-sm text-slate-600">Cash refunds ({{ number_format($summary['total']['refund_count']) }})</dt><dd class="mt-1 text-xl font-bold text-slate-900">₱{{ number_format((float) $summary['total']['refund'], 2) }}</dd></div>
                    <div><dt class="text-sm text-slate-600">After refunds</dt><dd class="mt-1 text-xl font-bold text-slate-900">₱{{ number_format((float) $summary['total']['less_refunds'], 2) }}</dd></div>
                @endif
            </dl>
            <details class="mt-3 text-sm text-slate-600">
                <summary class="min-h-11 cursor-pointer rounded py-3 font-medium underline decoration-slate-300 underline-offset-4 hover:text-slate-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">About this report</summary>
                <p class="max-w-prose pb-2">Sales use their original dates and totals. Cash refunds come from completed Warranty &amp; RMA refunds, using their completion dates. Costs and expenses are excluded.</p>
            </details>
        </section>

        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm" aria-label="Report detail">
            <div class="border-b border-slate-200 px-4 py-3"><h2 class="font-semibold text-slate-900">{{ $period->unit === 'day' ? 'Transactions' : ($period->unit === 'month' ? 'Daily summary' : 'Monthly summary') }}</h2></div>
            @if ($summary['total']['sales_count'] === 0 && $summary['total']['refund_count'] === 0)
                <p class="border-b border-slate-200 bg-slate-50 px-4 py-4 text-sm text-slate-600">{{ $includeRefunds ? 'No sales or cash refunds in this period.' : 'No sales in this period.' }}</p>
            @endif
            <div class="overflow-x-auto">
                <table class="table-soft w-full tabular-nums {{ $period->unit === 'day' || $includeRefunds ? 'min-w-[640px]' : '' }}">
                    <thead><tr>
                        @if ($period->unit === 'day')
                            <th>Time (Manila)</th>@if ($includeRefunds)<th>Event</th>@endif<th>Order reference</th><th>Customer</th><th>Sale amount</th>@if ($includeRefunds)<th>Cash refund</th>@endif
                        @else
                            <th>{{ $period->unit === 'year' ? 'Month' : 'Day' }}</th><th>Transactions</th>@if ($includeRefunds)<th>Refunds</th>@endif<th>Sales</th>@if ($includeRefunds)<th>Cash refunds</th><th>After refunds</th>@endif
                        @endif
                    </tr></thead>
                    <tbody>
                        @if ($period->unit === 'day')
                            @forelse ($events as $event)
                                <tr><td class="whitespace-nowrap">{{ $event['time'] }}</td>@if ($includeRefunds)<td>{{ ucfirst($event['type']) }}</td>@endif<td class="whitespace-nowrap">{{ $event['reference'] }}</td><td>{{ $event['customer'] }}</td><td>{{ $event['sale_amount'] === null ? '—' : '₱'.number_format((float) $event['sale_amount'], 2) }}</td>@if ($includeRefunds)<td>{{ $event['refund_amount'] === null ? '—' : '₱'.number_format((float) $event['refund_amount'], 2) }}</td>@endif</tr>
                            @empty
                                <tr><td colspan="{{ $includeRefunds ? 6 : 4 }}" class="px-4 py-8 text-center text-slate-600">{{ $includeRefunds ? 'No sales or cash refunds in this period.' : 'No sales in this period.' }}</td></tr>
                            @endforelse
                        @else
                            @foreach ($summary['buckets'] as $bucket)
                                <tr><td>{{ $bucket['label'] }}</td><td>{{ number_format($bucket['sales_count']) }}</td>@if ($includeRefunds)<td>{{ number_format($bucket['refund_count']) }}</td>@endif<td>₱{{ number_format((float) $bucket['sales'], 2) }}</td>@if ($includeRefunds)<td>₱{{ number_format((float) $bucket['refund'], 2) }}</td><td>₱{{ number_format((float) $bucket['less_refunds'], 2) }}</td>@endif</tr>
                            @endforeach
                        @endif
                    </tbody>
                </table>
            </div>
            @if ($events)<div class="p-4">{{ $events->links() }}</div>@endif
        </section>
        @endif
    </div>
</x-layouts.app>

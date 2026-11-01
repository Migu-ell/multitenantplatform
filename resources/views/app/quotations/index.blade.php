<x-layouts.app>
    <div class="mx-auto max-w-7xl space-y-6">
        <x-page-summary-hero page="quotations" eyebrow="Shop Quotations" title="Quotations"
                             description="Review saved prices, labor, and totals before recording a cash sale." :stats="$pageSummary">
            <x-slot:actions>
                @can('create', App\Models\Quotation::class)
                    <x-button href="{{ route('app.quotations.create') }}">New quotation</x-button>
                @endcan
            </x-slot:actions>
        </x-page-summary-hero>

        <x-card>
            <form method="GET" action="{{ route('app.quotations.index') }}" class="mb-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-[minmax(0,1.5fr)_repeat(4,minmax(0,1fr))_auto]">
                <label class="block text-sm font-medium text-slate-800">Customer name
                    <input type="search" name="name" value="{{ $filters['name'] ?? '' }}" placeholder="Search customer" class="mt-1 block w-full rounded-lg border-gray-300">
                </label>
                <label class="block text-sm font-medium text-slate-800">From
                    <input type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}" class="mt-1 block w-full rounded-lg border-gray-300">
                </label>
                <label class="block text-sm font-medium text-slate-800">To
                    <input type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}" class="mt-1 block w-full rounded-lg border-gray-300">
                </label>
                <label class="block text-sm font-medium text-slate-800">Status
                    <select name="status" class="mt-1 block w-full rounded-lg border-gray-300">
                        <option value="">All statuses</option>
                        <option value="pending" @selected(($filters['status'] ?? '') === 'pending')>Pending</option>
                        <option value="converted" @selected(($filters['status'] ?? '') === 'converted')>Converted</option>
                        <option value="expired" @selected(($filters['status'] ?? '') === 'expired')>Expired</option>
                    </select>
                </label>
                <label class="block text-sm font-medium text-slate-800">Sort
                    <select name="sort" class="mt-1 block w-full rounded-lg border-gray-300">
                        <option value="newest" @selected(($filters['sort'] ?? 'newest') === 'newest')>Newest first</option>
                        <option value="oldest" @selected(($filters['sort'] ?? '') === 'oldest')>Oldest first</option>
                        <option value="name_asc" @selected(($filters['sort'] ?? '') === 'name_asc')>Name A–Z</option>
                        <option value="name_desc" @selected(($filters['sort'] ?? '') === 'name_desc')>Name Z–A</option>
                    </select>
                </label>
                <div class="flex items-end gap-2 sm:col-span-2 xl:col-span-1">
                    <button type="submit" class="min-h-11 rounded-lg bg-green-700 px-4 py-2 font-semibold text-white hover:bg-green-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-green-700">Apply filters</button>
                    <a href="{{ route('app.quotations.index') }}" class="inline-flex min-h-11 items-center px-2 text-green-700 underline">Clear</a>
                </div>
            </form>
            <x-active-filters :clear-url="route('app.quotations.index')" />
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr class="border-b text-slate-700"><th scope="col" class="p-3">Quotation</th><th scope="col" class="p-3">Date</th><th scope="col" class="p-3">Customer</th><th scope="col" class="p-3">Total</th><th scope="col" class="p-3">Status</th></tr></thead>
                    <tbody>
                        @forelse($quotations as $quote)
                            <tr class="border-b">
                                <td class="p-3"><a class="break-all text-green-700 underline" href="{{ route('app.quotations.show', $quote) }}">{{ $quote->quote_no }}</a></td>
                                <td class="whitespace-nowrap p-3">{{ $quote->created_at->timezone('Asia/Manila')->format('M j, Y') }}</td>
                                <td class="p-3">{{ $quote->customer_name ?? 'Walk-in' }}</td>
                                <td class="whitespace-nowrap p-3">₱{{ number_format($quote->total_amount, 2) }}</td>
                                <td class="p-3">{{ $quote->status === 'converted' ? 'Converted' : (\App\Support\Sales\QuotationValidity::isExpired($quote->valid_until) ? 'Expired' : 'Pending') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="p-8 text-center text-gray-600">No quotations match these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
        <x-analytics-pagination :paginator="$quotations" label="Quotation pages" />
    </div>
</x-layouts.app>

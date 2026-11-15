<x-layouts.app title="Stock age and expiry">
    <div class="mx-auto max-w-7xl space-y-5">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <a href="{{ route('app.products.index') }}" class="text-sm font-semibold text-teal-700 underline">Back to inventory</a>
                <h1 class="mt-3 text-2xl font-semibold">Stock age and expiry</h1>
                <p class="mt-2 text-sm text-slate-600">Review after {{ $rules->ageDays }} days on hand. Warn {{ $rules->warningDays }} days before expiry. A delivery may match several filters.</p>
            </div>
            @if (auth()->user()->role === 'shop_admin')
                <a href="{{ route('app.settings.index') }}#stock-review-settings" class="btn-secondary">Change review windows</a>
            @endif
        </header>
        <form method="GET" class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
            <div class="w-full sm:w-auto">
                <label for="delivery-filter" class="form-label">Review</label>
                <select id="delivery-filter" name="filter" class="form-control w-full">
                    @foreach ($filters as $value => $label)<option value="{{ $value }}" @selected($filter === $value)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="w-full min-w-0 sm:min-w-48 sm:flex-1">
                <label for="delivery-search" class="form-label">Product, SKU or batch code</label>
                <input id="delivery-search" name="q" value="{{ $search }}" maxlength="100" type="search" class="form-control w-full">
            </div>
            <button class="btn-primary w-full sm:w-auto" type="submit">Apply filters</button>
        </form>
        <p class="text-sm text-slate-600">{{ number_format($totalUnits) }} remaining units in {{ $deliveries->total() }} matching deliveries.</p>
        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white" tabindex="0" role="region" aria-label="Stock age and expiry results">
            <table class="table-soft w-full min-w-[48rem]">
                <thead><tr><th>Product / delivery</th><th>Received date / age</th><th>Expiry</th><th>Units left</th><th>Review</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse ($deliveries as $delivery)
                        <tr>
                            <td>{{ $delivery->product->name }}<span class="block text-xs text-slate-600">#{{ $delivery->id }} · {{ $delivery->lot_code ?: 'Batch code not recorded' }}</span>
                                @if ($delivery->product->is_draft)<span class="block text-xs text-amber-800">Draft product</span>
                                @elseif (! $delivery->product->is_active)<span class="block text-xs text-slate-600">Archived product</span>@endif
                            </td>
                            <td>
                                {{ $delivery->received_on?->format('M d, Y') ?? 'Received date unknown' }}
                                @if ($delivery->received_on)<span class="block text-xs text-slate-600">{{ (int) \Carbon\CarbonImmutable::parse($delivery->received_on->toDateString(), 'Asia/Manila')->diffInDays($rules->today) }} days on hand</span>@endif
                            </td>
                            <td>{{ ! $delivery->product->tracks_expiry ? 'Expiry not tracked' : ($delivery->expires_on?->format('M d, Y') ?? 'Expiry date missing') }}</td>
                            <td class="tabular-nums">{{ $delivery->remaining_quantity }}</td>
                            <td>
                                @if ($rules->isExpired($delivery))<span class="block font-semibold text-red-700">Expired</span>@endif
                                @if ($rules->isNearExpiry($delivery))<span class="block text-amber-800">Near expiry</span>@endif
                                @if ($rules->isAged($delivery))<span class="block text-amber-800">Aged stock</span>@endif
                                @if ($delivery->clearance_review)<span class="block text-teal-800">Marked for clearance</span>@endif
                                @if ($delivery->product->tracks_expiry && ! $delivery->expires_on)<span class="block text-red-700">Verify expiry before sale</span>@endif
                            </td>
                            <td><a href="{{ route('app.deliveries.show', [$delivery->product, $delivery]) }}" class="action-link">Review #{{ $delivery->id }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6">No remaining stock matches these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $deliveries->links() }}
    </div>
</x-layouts.app>

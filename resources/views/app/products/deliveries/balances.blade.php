@if ($product->tracks_stock)
<section class="mt-6 rounded-xl border border-slate-200 bg-white p-5" aria-labelledby="delivery-balances-heading">
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <h2 id="delivery-balances-heading" class="text-lg font-semibold">Stock by delivery</h2>
        <a href="{{ route('app.deliveries.index') }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-teal-700 underline">Review stock age and expiry</a>
    </div>
    <p class="mb-3 text-sm text-slate-600">Keep the delivery reference with the physical stock so the cashier can record which units were picked.</p>
    <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Remaining delivery balances">
        <table class="table-soft w-full min-w-[40rem]">
            <thead><tr><th>Delivery</th><th>Received date</th><th>Expiry date</th><th>Remaining units</th><th>Actions</th></tr></thead>
            <tbody>
                @forelse ($deliveries as $delivery)
                    <tr>
                        <td>#{{ $delivery->id }}<span class="block text-xs text-slate-600">{{ $delivery->lot_code ?: 'Batch code not recorded' }}</span></td>
                        <td>{{ $delivery->received_on?->format('M d, Y') ?? 'Received date unknown' }}</td>
                        <td>{{ ! $product->tracks_expiry ? 'Expiry not tracked' : ($delivery->expires_on?->format('M d, Y') ?? 'Expiry date missing') }}</td>
                        <td>{{ $delivery->remaining_quantity }}</td>
                        <td><a class="action-link" href="{{ route('app.deliveries.show', [$product, $delivery]) }}">Review delivery #{{ $delivery->id }}</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5">No remaining delivery stock.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endif

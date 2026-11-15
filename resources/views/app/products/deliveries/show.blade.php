<x-layouts.app title="Review delivery">
    <div class="mx-auto max-w-4xl space-y-5">
        <header>
            <a href="{{ route('app.products.edit', $product) }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-teal-700 underline">Back to {{ $product->name }}</a>
            <h1 class="text-2xl font-semibold">Delivery #{{ $delivery->id }}</h1>
            <p class="mt-2 text-slate-600">{{ $product->name }} · {{ $delivery->remaining_quantity }} units remain</p>
        </header>
        @if (session('success'))<p class="text-sm text-emerald-800" role="status">{{ session('success') }}</p>@endif
        <x-form-errors />
        <dl class="grid gap-4 rounded-xl border border-slate-200 bg-white p-5 sm:grid-cols-2">
            <div><dt class="text-sm text-slate-600">Received date</dt><dd>{{ $delivery->received_on?->format('M d, Y') ?? 'Received date unknown' }}</dd></div>
            <div><dt class="text-sm text-slate-600">Expiry date</dt><dd>{{ ! $product->tracks_expiry ? 'Expiry not tracked' : ($delivery->expires_on?->format('M d, Y') ?? 'Expiry date missing') }}</dd></div>
            <div><dt class="text-sm text-slate-600">Batch code on package</dt><dd>{{ $delivery->lot_code ?: 'Not recorded' }}</dd></div>
            <div><dt class="text-sm text-slate-600">Initially recorded</dt><dd>{{ $delivery->initial_quantity }} units</dd></div>
            @if ($delivery->parent_delivery_id)<div><dt class="text-sm text-slate-600">Verified from delivery</dt><dd><a class="underline text-teal-700" href="{{ route('app.deliveries.show', [$product, $delivery->parent_delivery_id]) }}">#{{ $delivery->parent_delivery_id }}</a></dd></div>@endif
        </dl>
        @if ($verifiedDeliveries->isNotEmpty())
            <section class="rounded-xl border border-slate-200 bg-white p-5">
                <h2 class="text-lg font-semibold">Units assigned verified dates</h2>
                <ul class="mt-3 space-y-2 text-sm">
                    @foreach ($verifiedDeliveries as $verified)
                        <li>{{ $verified->initial_quantity }} units moved to
                            <a class="text-teal-700 underline" href="{{ route('app.deliveries.show', [$product, $verified]) }}">delivery #{{ $verified->id }}</a>
                            on {{ $verified->created_at->timezone('Asia/Manila')->format('M d, Y H:i') }}.
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
        @if ($rules->isExpired($delivery))<p role="status" class="font-medium text-red-700">Expired stock is held from checkout. Use the product's stock correction with a disposal reason after physical review.</p>
        @elseif ($product->tracks_expiry && ! $delivery->expires_on)<p class="text-sm text-red-700">Verify the labelled expiry before these units can be sold.</p>@endif
        @if (auth()->user()->role === 'shop_admin' && $delivery->remaining_quantity > 0)
            @if (! $delivery->received_on || ($product->tracks_expiry && ! $delivery->expires_on))
                <section class="rounded-xl border border-slate-200 bg-white p-5">
                    <h2 class="text-lg font-semibold">Verify missing dates</h2>
                    <p class="mt-2 text-sm text-slate-600">Check the package or delivery record. If only some units share these dates, enter that quantity. They receive a new delivery reference.</p>
                    <form method="POST" action="{{ route('app.deliveries.verify', [$product, $delivery]) }}" class="mt-4 space-y-3">
                        @csrf
                        <input name="expected_remaining" type="hidden" value="{{ $delivery->remaining_quantity }}">
                        <x-input name="quantity" label="Units physically verified" type="number" min="1" :max="$delivery->remaining_quantity" required />
                        @if (! $delivery->received_on)<x-input name="received_on" label="Verified received date" type="date" :max="now('Asia/Manila')->toDateString()" />@endif
                        @if ($product->tracks_expiry && ! $delivery->expires_on)<x-input name="expires_on" label="Expiry date on package" type="date" />@endif
                        @if (! $delivery->lot_code)<x-input name="lot_code" label="Batch code on package (optional)" maxlength="100" />@endif
                        <button type="submit" class="btn-primary">Save verified dates</button>
                    </form>
                </section>
            @endif
            @if ($delivery->clearance_review || $rules->canMarkForClearance($delivery))
                <section class="rounded-xl border border-slate-200 bg-white p-5">
                    <h2 class="text-lg font-semibold">Clearance review</h2>
                    <p class="my-3 text-sm text-slate-600">A review flag helps staff identify stock to sell first. Set any agreed discount at checkout.</p>
                    <form method="POST" action="{{ route('app.deliveries.clearance', [$product, $delivery]) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="clearance_review" value="{{ $delivery->clearance_review ? '0' : '1' }}">
                        <button class="btn-secondary" type="submit">{{ $delivery->clearance_review ? 'Remove clearance flag' : 'Mark for clearance' }}</button>
                    </form>
                </section>
            @endif
        @endif
        <section class="rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Movement history</h2>
            <div class="mt-3 overflow-x-auto" tabindex="0" role="region" aria-label="Delivery movement history">
                <table class="table-soft w-full min-w-[36rem]">
                    <thead><tr><th>When (Manila)</th><th>By</th><th>Change</th><th>Reason</th></tr></thead>
                    <tbody>
                        @forelse ($movements as $movement)
                            <tr><td>{{ $movement->stockLog->created_at->timezone('Asia/Manila')->format('M d, Y H:i') }}</td><td>{{ $movement->stockLog->actionBy?->name ?? 'Former staff' }}</td><td>{{ $movement->quantity > 0 ? '+' : '' }}{{ $movement->quantity }}</td><td>{{ $movement->stockLog->note }}</td></tr>
                        @empty
                            <tr><td colspan="4">Opening or verified stock. Future stock movements appear here.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $movements->links() }}
        </section>
    </div>
</x-layouts.app>

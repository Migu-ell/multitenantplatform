<x-layouts.app>
    <div class="mx-auto max-w-4xl space-y-6" x-data="{}">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-3xl font-bold text-slate-900">Quotation</h1>
            <div class="flex flex-wrap items-center gap-4">
                @if(! $quotation->converted_sale_id && $quotation->status === 'draft' && ! \App\Support\Sales\QuotationValidity::isExpired($quotation->valid_until))
                    @can('convert', $quotation)
                        <x-button type="button" x-ref="paymentTrigger" x-on:click="$refs.paymentDialog.showModal()">Record cash sale</x-button>
                    @endcan
                @endif
                <a class="inline-flex min-h-11 items-center text-green-700 underline" target="_blank" rel="noopener noreferrer" href="{{ route('app.quotations.pdf', $quotation) }}">Preview / print PDF<span class="sr-only"> (opens in a new tab)</span></a>
            </div>
        </div>
        @if($errors->any())
            <div role="alert" class="rounded-lg bg-red-50 p-4 text-red-800">
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif
        <x-card>@include('app.quotations._snapshot')</x-card>

        @if($quotation->converted_sale_id)
            <x-card>
                <h2 class="text-lg font-bold">Order {{ $quotation->convertedSale->order_reference }} recorded</h2>
                <div class="mt-4 rounded-xl bg-emerald-50 p-5 text-emerald-950" role="status">
                    <p class="font-semibold">Change</p>
                    <p class="mt-1 text-3xl font-bold tabular-nums sm:text-4xl">₱{{ number_format($quotation->convertedSale->change_amount, 2) }}</p>
                    <p class="mt-3 text-sm">Cash received: ₱{{ number_format($quotation->convertedSale->amount_paid, 2) }} · Sale total: ₱{{ number_format($quotation->convertedSale->total_amount, 2) }}</p>
                </div>
                <p class="mt-3 text-sm text-slate-600">This quotation has already been used for a sale.</p>
            </x-card>
        @elseif($quotation->status === 'draft' && \App\Support\Sales\QuotationValidity::isExpired($quotation->valid_until))
            <x-card><p class="font-semibold text-amber-900">This quotation has expired. Create a new quotation to review current prices and stock with the customer.</p></x-card>
        @else
            @can('convert', $quotation)
                <dialog id="quotation-payment" x-ref="paymentDialog" x-init="if (@js($errors->any())) $el.showModal()" x-on:close="$refs.paymentTrigger?.focus({ preventScroll: true })" x-on:click="if ($event.target === $el) $el.close()" class="decision-confirmation overflow-y-auto text-slate-900" aria-labelledby="quotation-payment-title">
                    <div class="p-5 sm:p-6">
                        <h2 id="quotation-payment-title" class="mb-3 text-xl font-bold">Record cash sale</h2>
                        <p class="mb-4 text-gray-600">Connect to the internet to record this sale. Items, prices, and available stock must still match this quotation. If anything changed, create a new quotation and review it with the customer.</p>
                        @if($errors->any())
                            <div role="alert" class="mb-4 rounded-lg bg-red-50 p-4 text-red-800">
                                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                            </div>
                        @endif
                        <form action="{{ route('app.quotations.convert', $quotation) }}" method="POST" class="space-y-4" x-data="{ paid: {{ Illuminate\Support\Js::from(old('amount_paid', $quotation->total_amount)) }}, total: {{ Illuminate\Support\Js::from((float) $quotation->total_amount) }} }" data-confirm-title="Record cash sale?" data-confirm-message="Record a ₱{{ number_format($quotation->total_amount, 2) }} cash sale for {{ $quotation->customer_name ?? 'Walk-in customer' }}. Check the cash received and change before finalizing.">
                            @csrf
                            @foreach(($deliveryProducts ?? collect()) as $deliveryProduct)
                                @if($deliveryProduct['tracks_stock'])
                                    @php($requiredDeliveryQuantity = $quotation->items->where('product_id', $deliveryProduct['id'])->sum('quantity'))
                                    <fieldset class="space-y-3 border-t border-slate-200 pt-4">
                                        <legend class="font-semibold text-slate-900">{{ $deliveryProduct['name'] }} · pick {{ $requiredDeliveryQuantity }}</legend>
                                        <p class="text-sm text-slate-600">Enter the actual quantities picked. Split the quantity across deliveries when needed. Earliest eligible expiry, then oldest received, is recommended.</p>
                                        @foreach(collect($deliveryProduct['stock_deliveries'])->sortBy(fn ($delivery) => ($deliveryProduct['tracks_expiry'] ? ($delivery['expires_on'] ?? '9999') : '') . ($delivery['received_on'] ?? '9999')) as $delivery)
                                            @php($shopDay = now('Asia/Manila')->toDateString())
                                            @php($deliveryBlocked = ($delivery['received_on'] && $delivery['received_on'] > $shopDay) || ($delivery['expires_on'] && $delivery['expires_on'] < $shopDay) || ($deliveryProduct['tracks_expiry'] && ! $delivery['expires_on']))
                                            <label class="flex items-start justify-between gap-3 text-sm text-slate-800">
                                                <span>Delivery #{{ $delivery['id'] }}{{ $delivery['lot_code'] ? ' · Lot '.$delivery['lot_code'] : '' }}<br>{{ $delivery['received_on'] ? 'Received '.$delivery['received_on'] : 'Received date unknown' }} · {{ $delivery['expires_on'] ? 'Expires '.$delivery['expires_on'] : ($deliveryProduct['tracks_expiry'] ? 'Expiry date missing' : 'Expiry not tracked') }}<br>{{ $deliveryBlocked ? 'Cannot sell · separate for review' : $delivery['remaining_quantity'].' available' }}</span>
                                                <input type="hidden" name="delivery_allocations[{{ $deliveryProduct['id'] }}][{{ $delivery['id'] }}][delivery_id]" value="{{ $delivery['id'] }}" @disabled($deliveryBlocked)>
                                                <input type="number" name="delivery_allocations[{{ $deliveryProduct['id'] }}][{{ $delivery['id'] }}][quantity]" value="{{ old('delivery_allocations.'.$deliveryProduct['id'].'.'.$delivery['id'].'.quantity', 0) }}" min="0" max="{{ $delivery['remaining_quantity'] }}" step="1" @disabled($deliveryBlocked) aria-label="Quantity picked from delivery {{ $delivery['id'] }} for {{ $deliveryProduct['name'] }}" class="form-control min-h-11 w-20 shrink-0 px-2">
                                            </label>
                                        @endforeach
                                        @if(count($deliveryProduct['stock_deliveries']) === 0)<p class="text-sm text-red-800">No delivery stock is available. Ask the inventory clerk to verify this product before recording the sale.</p>@endif
                                    </fieldset>
                                @endif
                            @endforeach
                            <label class="block font-medium text-slate-800">Cash received (₱)
                                <input type="number" name="amount_paid" step="0.01" min="{{ $quotation->total_amount }}" required x-model="paid" class="mt-1 block w-full rounded-lg border-gray-300 sm:max-w-xs">
                            </label>
                            <div class="rounded-xl bg-emerald-50 p-5 text-emerald-950" aria-live="polite">
                                <p class="font-semibold">Change</p>
                                <p class="mt-1 text-3xl font-bold tabular-nums sm:text-4xl" x-text="'₱' + Math.max(0, Number(paid || 0) - total).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })">₱0.00</p>
                                <p class="mt-3 text-sm">Sale total: ₱{{ number_format($quotation->total_amount, 2) }}</p>
                                <p x-show="paid !== '' && Number(paid) < total" x-cloak class="mt-2 text-sm font-semibold text-red-800">Cash received must cover the sale total.</p>
                            </div>
                            <label class="flex items-start gap-2 text-sm text-slate-800"><input type="checkbox" name="confirmed" value="1" required class="mt-1"><span>I checked the quotation, labor, and discount with the customer and received cash payment.</span></label>
                            <div class="flex flex-wrap items-center gap-4">
                                <x-button type="submit">Record cash sale</x-button>
                                <button type="button" x-on:click="$refs.paymentDialog.close()" class="inline-flex min-h-11 items-center text-gray-600 underline">Cancel</button>
                            </div>
                        </form>
                    </div>
                </dialog>
            @endcan
        @endif
        <a href="{{ route('app.quotations.index') }}" class="inline-flex min-h-11 items-center text-gray-600 underline">Back to quotations</a>
    </div>
</x-layouts.app>

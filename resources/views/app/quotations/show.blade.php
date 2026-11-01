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

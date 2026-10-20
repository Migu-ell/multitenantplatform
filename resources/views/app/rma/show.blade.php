<x-layouts.app title="Warranty claim">
    @php
        $item = $claim->item;
        $sale = $item->sale;
        $statusClass = match ($claim->status) {
            'pending' => 'bg-amber-100 text-amber-900',
            'rejected' => 'bg-rose-100 text-rose-900',
            default => 'bg-emerald-100 text-emerald-900',
        };
    @endphp
    <div class="page-shell max-w-5xl space-y-6">
        <header>
            <a href="{{ route('app.rma.index') }}" class="btn-ghost -ml-3 mb-3 inline-flex">← Back to warranty and returns</a>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 class="page-heading">Claim #{{ $claim->id }}</h1>
                    <p class="page-subheading break-words">{{ $sale->order_reference }} · {{ $sale->purchaser_name ?? $sale->customer?->name ?? 'Walk-in' }}</p>
                </div>
                <span class="inline-flex rounded-full px-3 py-1 text-sm font-semibold {{ $statusClass }}">{{ ucfirst($claim->status) }}</span>
            </div>
        </header>

        @if (session('success'))
            <div class="alert alert-success" role="status">{{ session('success') }}</div>
        @endif
        <x-form-errors />

        <section class="surface-panel p-4 sm:p-6" aria-labelledby="claim-details-heading">
            <h2 id="claim-details-heading" class="section-heading">Claim details</h2>
            <dl class="mt-4 grid gap-4 sm:grid-cols-2">
                <div><dt class="text-sm text-slate-600">Item</dt><dd class="mt-1 font-medium text-slate-900">{{ $item->name }}</dd></div>
                <div><dt class="text-sm text-slate-600">Claimed units</dt><dd class="mt-1 font-medium tabular-nums text-slate-900">{{ $claim->quantity }}</dd></div>
                <div><dt class="text-sm text-slate-600">Original purchase</dt><dd class="mt-1 text-slate-900">{{ $sale->saleTime()?->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>
                <div><dt class="text-sm text-slate-600">Order</dt><dd class="mt-1 break-all text-slate-900">{{ $sale->order_reference }}</dd></div>
                @if ($claim->warranty_verified_at)
                    <div><dt class="text-sm text-slate-600">Warranty checked</dt><dd class="mt-1 text-slate-900">{{ $claim->warranty_verified_at->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>
                @endif
                <div class="sm:col-span-2"><dt class="text-sm text-slate-600">Issue and notes</dt><dd class="mt-1 whitespace-pre-wrap break-words text-slate-900">{{ $claim->reason }}</dd></div>
                @if ($claim->intake_notes)
                    <div class="sm:col-span-2"><dt class="text-sm text-slate-600">Follow-up notes</dt><dd class="mt-1 whitespace-pre-wrap break-words text-slate-900">{{ $claim->intake_notes }}</dd></div>
                @endif
            </dl>
        </section>

        @if ($claim->status === 'pending')
            <section class="surface-panel p-4 sm:p-6" aria-labelledby="resolve-heading">
                <h2 id="resolve-heading" class="section-heading">Record outcome</h2>
                <p class="section-description">Choose the outcome after the customer receives a refund or replacement, or reject the claim.</p>
                <form method="POST" action="{{ route('app.rma.resolve', $claim) }}" data-confirm-title="Save customer outcome?" data-confirm-message="This records the final outcome for claim #{{ $claim->id }}. Shop stock changes only for a shop stock replacement." x-data="{ decision: @js(old('decision', '')), replacementSource: @js(old('replacement_source', 'shop_stock')) }" class="mt-5 space-y-5">
                    @csrf
                    <div>
                        <label for="decision" class="form-label">Decision <span class="text-red-700">*</span></label>
                        <select id="decision" name="decision" x-model="decision" required class="form-control text-base placeholder:text-slate-600 w-full sm:max-w-sm" aria-describedby="decision-help">
                            <option value="">Select an outcome</option>
                            <option value="rejected">Reject claim</option>
                            <option value="refunded">Record cash refund</option>
                            <option value="replaced">Customer received replacement</option>
                        </select>
                        <p id="decision-help" class="form-help">A cash refund is the amount actually handed to the customer.</p>
                    </div>

                    <div x-show="decision === 'refunded'" x-cloak>
                        <label for="refund_amount" class="form-label">Cash handed to customer (₱) <span class="text-red-700">*</span></label>
                        <input id="refund_amount" name="refund_amount" type="number" min="0.01" step="0.01" value="{{ old('refund_amount') }}" x-bind:disabled="decision !== 'refunded'" x-bind:required="decision === 'refunded'" class="form-control text-base placeholder:text-slate-600 w-full sm:max-w-xs" aria-describedby="refund-help">
                        <p id="refund-help" class="form-help">Maximum for these units: ₱{{ number_format($maximumRefund, 2) }}</p>
                    </div>

                    <div x-show="decision === 'replaced'" x-cloak class="space-y-4">
                        <div>
                            <label for="replacement_source" class="form-label">Replacement source <span class="text-red-700">*</span></label>
                            <select id="replacement_source" name="replacement_source" x-model="replacementSource" x-bind:disabled="decision !== 'replaced'" x-bind:required="decision === 'replaced'" class="form-control text-base w-full sm:max-w-sm">
                                <option value="shop_stock">Shop stock</option>
                                <option value="manufacturer">Manufacturer</option>
                            </select>
                        </div>
                        <div x-show="replacementSource === 'shop_stock'" x-cloak>
                            <label for="replacement_product_id" class="form-label">Product from shop stock <span class="text-red-700">*</span></label>
                            <input id="replacement_product_id" name="replacement_product_id" type="text" inputmode="numeric" list="replacement-products" value="{{ old('replacement_product_id') }}" x-bind:disabled="decision !== 'replaced' || replacementSource !== 'shop_stock'" x-bind:required="decision === 'replaced' && replacementSource === 'shop_stock'" autocomplete="off" placeholder="Choose a SKU or product" class="form-control text-base w-full" aria-describedby="replacement-help">
                            <datalist id="replacement-products">
                                @foreach ($products as $product)
                                    <option value="{{ $product->id }}" label="{{ $product->sku ? $product->sku.' · ' : '' }}{{ $product->name }} · {{ $product->stock }} in stock"></option>
                                @endforeach
                            </datalist>
                            <p id="replacement-help" class="form-help">{{ $claim->quantity }} {{ $claim->quantity === 1 ? 'unit is' : 'units are' }} removed from shop stock when saved.</p>
                        </div>
                        <p x-show="replacementSource === 'manufacturer'" x-cloak class="text-sm text-slate-700">The manufacturer supplied the replacement. Shop stock is unchanged.</p>
                    </div>

                    <div>
                        <label for="resolution_notes" class="form-label">Decision notes <span class="text-red-700">*</span></label>
                        <textarea id="resolution_notes" name="resolution_notes" rows="4" maxlength="2000" required class="form-control text-base placeholder:text-slate-600 w-full" placeholder="Record why and what the customer received">{{ old('resolution_notes') }}</textarea>
                    </div>

                    <div class="flex flex-wrap gap-3">
                        <button type="submit" class="btn-primary">Save outcome</button>
                    </div>
                </form>
            </section>
        @else
            <section class="surface-panel p-4 sm:p-6" aria-labelledby="resolution-heading">
                <h2 id="resolution-heading" class="section-heading">Customer outcome</h2>
                <dl class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div><dt class="text-sm text-slate-600">Outcome</dt><dd class="mt-1 font-medium text-slate-900">{{ ucfirst($claim->status) }}</dd></div>
                    <div><dt class="text-sm text-slate-600">Resolved by</dt><dd class="mt-1 text-slate-900">{{ $claim->resolver?->name ?? 'Former staff member' }}</dd></div>
                    @if ($claim->resolved_at)
                        <div><dt class="text-sm text-slate-600">Resolved</dt><dd class="mt-1 text-slate-900">{{ $claim->resolved_at->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>
                    @endif
                    @if ($claim->status === 'refunded')
                        <div><dt class="text-sm text-slate-600">Cash handed to customer</dt><dd class="mt-1 font-semibold tabular-nums text-slate-900">₱{{ number_format($claim->refund_amount, 2) }}</dd></div>
                    @elseif ($claim->status === 'replaced')
                        <div><dt class="text-sm text-slate-600">Replacement source</dt><dd class="mt-1 text-slate-900">{{ $claim->replacement_product_id ? 'Shop stock' : ($claim->replacement_name === 'Provided by manufacturer' ? 'Manufacturer' : 'Not recorded') }}</dd></div>
                        <div><dt class="text-sm text-slate-600">Replacement</dt><dd class="mt-1 text-slate-900">{{ $claim->replacement_name ?? ($claim->replacement_product_id ? 'Product #'.$claim->replacement_product_id : 'Not recorded') }}</dd></div>
                        @if ($claim->released_at)
                            <div><dt class="text-sm text-slate-600">Customer received replacement</dt><dd class="mt-1 text-slate-900">{{ $claim->released_at->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>
                        @endif
                    @endif
                    <div class="sm:col-span-2"><dt class="text-sm text-slate-600">Decision notes</dt><dd class="mt-1 whitespace-pre-wrap text-slate-900">{{ $claim->resolution_notes }}</dd></div>
                </dl>
            </section>
        @endif
        @if ($claim->status === 'pending')
            <section class="surface-panel p-4 sm:p-6" aria-labelledby="note-heading">
                <h2 id="note-heading" class="section-heading">Add a note while pending</h2>
                <form method="POST" action="{{ route('app.rma.note', $claim) }}" class="mt-4 space-y-3">
                    @csrf
                    <label for="note" class="form-label">Follow-up note</label>
                    <textarea id="note" name="note" rows="2" maxlength="500" required class="form-control text-base w-full" placeholder="Add an update before deciding the outcome">{{ old('note') }}</textarea>
                    <button type="submit" class="btn-secondary min-h-11">Add note</button>
                </form>
            </section>
        @endif

        @if ($claim->claimant_name || $claim->claimant_contact || $claim->serial_number || $claim->warranty_verification_notes
            || $claim->manufacturer_name || $claim->manufacturer_reference || $claim->manufacturer_notes
            || $claim->manufacturer_sent_at || $claim->manufacturer_decided_at
            || in_array($claim->manufacturer_status, ['awaiting_review', 'approved', 'rejected'], true))
            <details class="surface-panel p-4 sm:p-6">
                <summary class="cursor-pointer font-semibold text-slate-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">Older claim details</summary>
                <dl class="mt-5 grid gap-4 sm:grid-cols-2">
                    @if ($claim->claimant_name)<div><dt class="text-sm text-slate-600">Claimant</dt><dd class="mt-1 break-words text-slate-900">{{ $claim->claimant_name }}</dd></div>@endif
                    @if ($claim->claimant_contact)<div><dt class="text-sm text-slate-600">Contact</dt><dd class="mt-1 break-words text-slate-900">{{ $claim->claimant_contact }}</dd></div>@endif
                    @if ($claim->serial_number)<div><dt class="text-sm text-slate-600">Serial number</dt><dd class="mt-1 break-all text-slate-900">{{ $claim->serial_number }}</dd></div>@endif
                    @if ($claim->warranty_verification_notes)<div class="sm:col-span-2"><dt class="text-sm text-slate-600">Warranty check</dt><dd class="mt-1 whitespace-pre-wrap break-words text-slate-900">{{ $claim->warranty_verification_notes }}</dd></div>@endif
                    @if (in_array($claim->manufacturer_status, ['awaiting_review', 'approved', 'rejected'], true))<div><dt class="text-sm text-slate-600">Manufacturer review</dt><dd class="mt-1 text-slate-900">{{ match ($claim->manufacturer_status) { 'awaiting_review' => 'Awaiting review', 'approved' => 'Approved', default => 'Rejected' } }}</dd></div>@endif
                    @if ($claim->manufacturer_name)<div><dt class="text-sm text-slate-600">Manufacturer or supplier</dt><dd class="mt-1 text-slate-900">{{ $claim->manufacturer_name }}</dd></div>@endif
                    @if ($claim->manufacturer_reference)<div><dt class="text-sm text-slate-600">Manufacturer reference</dt><dd class="mt-1 break-all text-slate-900">{{ $claim->manufacturer_reference }}</dd></div>@endif
                    @if ($claim->manufacturer_sent_at)<div><dt class="text-sm text-slate-600">Sent for review</dt><dd class="mt-1 text-slate-900">{{ $claim->manufacturer_sent_at->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>@endif
                    @if ($claim->manufacturer_decided_at)<div><dt class="text-sm text-slate-600">Manufacturer decision recorded</dt><dd class="mt-1 text-slate-900">{{ $claim->manufacturer_decided_at->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>@endif
                    @if ($claim->manufacturer_notes)<div class="sm:col-span-2"><dt class="text-sm text-slate-600">Manufacturer notes</dt><dd class="mt-1 whitespace-pre-wrap break-words text-slate-900">{{ $claim->manufacturer_notes }}</dd></div>@endif
                </dl>
            </details>
        @endif
    </div>
</x-layouts.app>

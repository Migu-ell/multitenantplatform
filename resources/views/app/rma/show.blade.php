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
    <div class="page-shell max-w-7xl space-y-6">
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
                <div><dt class="text-sm text-slate-600">Product</dt><dd class="mt-1 font-medium text-slate-900">{{ $item->name }}</dd></div>
                <div><dt class="text-sm text-slate-600">Claimed units</dt><dd class="mt-1 font-medium tabular-nums text-slate-900">{{ $claim->quantity }}</dd></div>
                <div><dt class="text-sm text-slate-600">Purchase / cash payment</dt><dd class="mt-1 text-slate-900">{{ $sale->saleTime()?->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>
                <div><dt class="text-sm text-slate-600">Paid by customer</dt><dd class="mt-1 font-semibold tabular-nums text-slate-900">₱{{ number_format($sale->total_amount, 2) }} · {{ ucfirst($sale->payment_method) }}</dd></div>
                <div><dt class="text-sm text-slate-600">Saved in MTP</dt><dd class="mt-1 text-slate-900">{{ $sale->created_at?->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>
                <div class="sm:col-span-2"><dt class="text-sm text-slate-600">Reported issue</dt><dd class="mt-1 whitespace-pre-wrap text-slate-900">{{ $claim->reason }}</dd></div>
            </dl>
            <p class="mt-5 rounded-lg bg-slate-50 p-3 text-sm text-slate-700">The original receipt stays on record. Defective units are not added back to inventory automatically.</p>
        </section>

        @if ($intakeEnabled ?? false)
            <section class="surface-panel p-4 sm:p-6" aria-labelledby="intake-heading">
                <h2 id="intake-heading" class="section-heading">Customer and intake</h2>
                <dl class="mt-4 grid min-w-0 gap-4 sm:grid-cols-2">
                    <div class="min-w-0"><dt class="text-sm text-slate-600">Claimant</dt><dd class="mt-1 break-words text-slate-900">{{ $claim->claimant_name ?? 'Not recorded' }}</dd></div>
                    <div class="min-w-0"><dt class="text-sm text-slate-600">Phone or email</dt><dd class="mt-1 break-words text-slate-900">{{ $claim->claimant_contact ?? 'Not recorded' }}</dd></div>
                    <div class="min-w-0"><dt class="text-sm text-slate-600">Serial number</dt><dd class="mt-1 break-all text-slate-900">{{ $claim->serial_number ?? 'Not recorded' }}</dd></div>
                    <div class="min-w-0"><dt class="text-sm text-slate-600">Filed by</dt><dd class="mt-1 break-words text-slate-900">{{ $claim->creator?->name ?? 'Former staff member' }}</dd></div>
                    <div class="min-w-0 sm:col-span-2"><dt class="text-sm text-slate-600">Condition and accessories received</dt><dd class="mt-1 whitespace-pre-wrap break-words text-slate-900">{{ $claim->intake_notes ?? 'Not recorded' }}</dd></div>
                    <div class="min-w-0 sm:col-span-2"><dt class="text-sm text-slate-600">Warranty proof and terms checked</dt><dd class="mt-1 whitespace-pre-wrap break-words text-slate-900">{{ $claim->warranty_verification_notes ?? 'Verification details were not recorded for this older claim.' }}</dd></div>
                    @if ($claim->warranty_verified_at)
                        <div><dt class="text-sm text-slate-600">Warranty check recorded</dt><dd class="mt-1 text-slate-900">{{ $claim->warranty_verified_at->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>
                    @endif
                </dl>
            </section>
        @endif

        <div class="grid items-start gap-6 lg:grid-cols-2">
        @if ($claim->status === 'pending')
            <section class="surface-panel p-4 sm:p-6" aria-labelledby="resolve-heading">
                <h2 id="resolve-heading" class="section-heading">Customer outcome</h2>
                <p class="section-description">The shop can replace or refund now, or leave this claim pending while waiting for manufacturer review. A replacement removes the claimed quantity from the selected product's stock.</p>
                <form method="POST" action="{{ route('app.rma.resolve', $claim) }}" data-confirm-title="Save customer outcome?" data-confirm-message="Resolve {{ $claim->quantity }} {{ $claim->quantity === 1 ? 'unit' : 'units' }} of {{ $item->name }}. A refund records cash handed to the customer; a replacement removes the selected units from stock. Defective units are never added back automatically. This decision cannot be repeated." x-data="{ decision: @js(old('decision', '')) }" class="mt-5 space-y-5">
                    @csrf
                    <div>
                        <label for="decision" class="form-label">Decision <span class="text-red-700">*</span></label>
                        <select id="decision" name="decision" x-model="decision" required class="form-control text-base placeholder:text-slate-600 w-full sm:max-w-sm" aria-describedby="decision-help">
                            <option value="">Select an outcome</option>
                            <option value="rejected">Reject claim</option>
                            <option value="refunded">Record cash refund</option>
                            <option value="replaced">Replace product</option>
                        </select>
                        <p id="decision-help" class="form-help">A cash refund is the amount actually handed to the customer.</p>
                    </div>

                    <div x-show="decision === 'refunded'" x-cloak>
                        <label for="refund_amount" class="form-label">Cash handed to customer (₱) <span class="text-red-700">*</span></label>
                        <input id="refund_amount" name="refund_amount" type="number" min="0.01" step="0.01" value="{{ old('refund_amount') }}" x-bind:disabled="decision !== 'refunded'" x-bind:required="decision === 'refunded'" class="form-control text-base placeholder:text-slate-600 w-full sm:max-w-xs" aria-describedby="refund-help">
                        <p id="refund-help" class="form-help">Maximum allowed for these units: {{ $maximumRefund }}. Record only cash that was paid out.</p>
                    </div>

                    <div x-show="decision === 'replaced'" x-cloak>
                        <label for="replacement_product_id" class="form-label">Replacement product <span class="text-red-700">*</span></label>
                        <input id="replacement_product_id" name="replacement_product_id" type="text" inputmode="numeric" list="replacement-products" value="{{ old('replacement_product_id') }}" x-bind:disabled="decision !== 'replaced'" x-bind:required="decision === 'replaced'" autocomplete="off" placeholder="Search SKU or name, then choose a product" class="form-control text-base placeholder:text-slate-600 w-full" aria-describedby="replacement-help">
                        <datalist id="replacement-products">
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}" label="{{ $product->sku ? $product->sku.' · ' : '' }}{{ $product->name }} · {{ $product->stock }} in stock"></option>
                            @endforeach
                        </datalist>
                        <p id="replacement-help" class="form-help">Choose a suggested product. Its ID fills the field, and {{ $claim->quantity }} {{ $claim->quantity === 1 ? 'unit is' : 'units are' }} removed from stock when the claim is resolved.</p>
                    </div>

                    <div>
                        <label for="resolution_notes" class="form-label">Resolution notes <span class="text-red-700">*</span></label>
                        <textarea id="resolution_notes" name="resolution_notes" rows="4" maxlength="2000" required class="form-control text-base placeholder:text-slate-600 w-full" placeholder="Explain the decision and any handover details">{{ old('resolution_notes') }}</textarea>
                    </div>

                    <div class="flex flex-wrap gap-3">
                        <button type="submit" class="btn-primary">Save resolution</button>
                        <a href="{{ route('app.rma.index') }}" class="btn-secondary">Cancel</a>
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
                        <div><dt class="text-sm text-slate-600">Replacement</dt><dd class="mt-1 text-slate-900">{{ $claim->replacement_name ?? 'Product #'.$claim->replacement_product_id }}</dd></div>
                    @endif
                    <div class="sm:col-span-2"><dt class="text-sm text-slate-600">Notes</dt><dd class="mt-1 whitespace-pre-wrap text-slate-900">{{ $claim->resolution_notes }}</dd></div>
                </dl>
            </section>
        @endif
        <section class="surface-panel p-4 sm:p-6" aria-labelledby="manufacturer-heading">
            <h2 id="manufacturer-heading" class="section-heading">Manufacturer review</h2>
            <p class="section-description">Record the shop's follow-up with the manufacturer or supplier. This record does not submit a claim, move stock, or decide what the customer receives.</p>
            <dl class="mt-4 grid gap-4 sm:grid-cols-2">
                <div><dt class="text-sm text-slate-600">Review status</dt><dd class="mt-1 font-medium text-slate-900">{{ match ($claim->manufacturer_status) { 'awaiting_review' => 'Awaiting review', 'approved' => 'Approved', 'rejected' => 'Rejected', default => 'Not sent' } }}</dd></div>
                @if ($claim->manufacturer_name)
                    <div><dt class="text-sm text-slate-600">Manufacturer or supplier</dt><dd class="mt-1 text-slate-900">{{ $claim->manufacturer_name }}</dd></div>
                @endif
                @if ($claim->manufacturer_reference)
                    <div><dt class="text-sm text-slate-600">Reference</dt><dd class="mt-1 break-all text-slate-900">{{ $claim->manufacturer_reference }}</dd></div>
                @endif
                @if ($claim->manufacturer_sent_at)
                    <div><dt class="text-sm text-slate-600">Submitted for review</dt><dd class="mt-1 text-slate-900">{{ $claim->manufacturer_sent_at->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>
                @endif
                @if ($claim->manufacturer_decided_at)
                    <div><dt class="text-sm text-slate-600">Decision recorded</dt><dd class="mt-1 text-slate-900">{{ $claim->manufacturer_decided_at->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>
                @endif
                @if ($claim->manufacturer_notes)
                    <div class="sm:col-span-2"><dt class="text-sm text-slate-600">Review notes</dt><dd class="mt-1 whitespace-pre-wrap text-slate-900">{{ $claim->manufacturer_notes }}</dd></div>
                @endif
            </dl>
            @if (in_array($claim->manufacturer_status, ['not_sent', 'awaiting_review'], true))
                <form method="POST" action="{{ route('app.rma.manufacturer', $claim) }}" data-confirm-title="Save manufacturer review?" data-confirm-message="Record the manufacturer follow-up for {{ $claim->quantity }} {{ $claim->quantity === 1 ? 'unit' : 'units' }} of {{ $item->name }}. This does not refund the customer, return defective stock, or change replacement stock." class="mt-5 space-y-4 border-t border-slate-200 pt-5">
                    @csrf
                    @if ($claim->manufacturer_status === 'not_sent')
                        <input type="hidden" name="manufacturer_status" value="awaiting_review">
                        <h3 class="font-semibold text-slate-900">Record submission for review</h3>
                        <p class="text-sm text-slate-600">Save this after the shop has contacted or sent the item to the manufacturer or supplier.</p>
                    @else
                        <h3 class="font-semibold text-slate-900">Record manufacturer's decision</h3>
                        <div>
                            <label for="manufacturer_status" class="form-label">Decision <span class="text-red-700">*</span></label>
                            <select id="manufacturer_status" name="manufacturer_status" required class="form-control text-base placeholder:text-slate-600 w-full sm:max-w-sm">
                                <option value="">Choose a decision</option>
                                <option value="approved" @selected(old('manufacturer_status') === 'approved')>Approved</option>
                                <option value="rejected" @selected(old('manufacturer_status') === 'rejected')>Rejected</option>
                            </select>
                        </div>
                    @endif
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="manufacturer_name" class="form-label">Manufacturer or supplier <span class="text-red-700">*</span></label>
                            <input id="manufacturer_name" name="manufacturer_name" type="text" maxlength="255" required value="{{ old('manufacturer_name', $claim->manufacturer_name) }}" class="form-control text-base placeholder:text-slate-600 w-full">
                        </div>
                        <div>
                            <label for="manufacturer_reference" class="form-label">Reference (optional)</label>
                            <input id="manufacturer_reference" name="manufacturer_reference" type="text" maxlength="255" value="{{ old('manufacturer_reference', $claim->manufacturer_reference) }}" class="form-control text-base placeholder:text-slate-600 w-full">
                        </div>
                    </div>
                    <div>
                        <label for="manufacturer_notes" class="form-label">Review notes (optional)</label>
                        <textarea id="manufacturer_notes" name="manufacturer_notes" rows="3" maxlength="2000" class="form-control text-base placeholder:text-slate-600 w-full">{{ old('manufacturer_notes', $claim->manufacturer_notes) }}</textarea>
                    </div>
                    <button type="submit" class="btn-primary">{{ $claim->manufacturer_status === 'not_sent' ? 'Record submission' : 'Save manufacturer decision' }}</button>
                </form>
            @endif
        </section>

        </div>

        @if (($releaseEnabled ?? false) && $claim->status === 'replaced')
            <section class="surface-panel p-4 sm:p-6" aria-labelledby="collection-heading">
                <h2 id="collection-heading" class="section-heading">Replacement collection</h2>
                @if ($claim->released_at)
                    <dl class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div><dt class="text-sm text-slate-600">Collected</dt><dd class="mt-1 text-slate-900">{{ $claim->released_at->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</dd></div>
                        <div><dt class="text-sm text-slate-600">Recorded by</dt><dd class="mt-1 break-words text-slate-900">{{ $claim->releaser?->name ?? 'Former staff member' }}</dd></div>
                    </dl>
                @else
                    <p class="section-description">Record this after the customer receives the replacement. Its stock movement was already recorded with the customer outcome.</p>
                    <form method="POST" action="{{ route('app.rma.release', $claim) }}" class="mt-4" data-confirm-title="Record replacement collection?" data-confirm-message="Confirm the customer has received the replacement for claim #{{ $claim->id }}. This records the handover once and does not change stock or record another refund.">
                        @csrf
                        <button type="submit" class="btn-primary min-h-11">Record collection</button>
                    </form>
                @endif
            </section>
        @endif
    </div>
</x-layouts.app>

<x-layouts.app title="Warranty and returns">
    <div class="page-shell space-y-6">
        <x-page-summary-hero page="warranty" eyebrow="Shop Warranty" title="Warranty and returns"
                             description="Look up an order, verify its warranty with the customer, and manage open claims." :stats="$pageSummary">
            <x-slot:actions>
                <a href="#claims-heading" class="inline-flex min-h-11 items-center rounded-lg px-3 py-2 text-sm font-semibold text-cyan-200 underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-cyan-300">View claims ({{ number_format($claims->total()) }})</a>
            </x-slot:actions>
        </x-page-summary-hero>

        @if (session('success'))
            <div class="alert alert-success" role="status">{{ session('success') }}</div>
        @endif
        <x-form-errors />

        <div class="min-w-0 space-y-6">
        <div class="min-w-0 space-y-4">

        <section class="surface-panel p-4 sm:p-6" aria-labelledby="receipt-search-heading">
            <h2 id="receipt-search-heading" class="section-heading">Find an order</h2>
            <p class="section-description">Find the purchase, then check the customer's receipt and applicable warranty terms.</p>
            <form method="GET" action="{{ route('app.rma.index') }}" role="search" class="mt-4 grid gap-4 sm:grid-cols-2">
                @if ($importedSalesSources->isNotEmpty())
                <div class="min-w-0">
                    <label for="rma-receipt-scope" class="form-label">Receipt type</label>
                    <select id="rma-receipt-scope" name="receipt_scope" class="form-control text-base placeholder:text-slate-600 min-h-11 w-full pr-10">
                        <option value="native" @selected(request('receipt_scope', 'native') === 'native')>MTP order or receipt</option>
                        <option value="imported" @selected(request('receipt_scope') === 'imported')>Original imported receipt</option>
                    </select>
                </div>
                <div class="min-w-0">
                    <label for="rma-source-system" class="form-label">Import source</label>
                    <select id="rma-source-system" name="source_system" class="form-control text-base placeholder:text-slate-600 min-h-11 w-full pr-10" aria-describedby="rma-source-help">
                        <option value="">Choose import source</option>
                        @foreach (($importedSalesSources ?? []) as $source)
                            <option value="{{ $source }}" @selected(request('source_system') === $source)>{{ $source }}</option>
                        @endforeach
                    </select>
                    <p id="rma-source-help" class="form-help">Used only for original imported receipts.</p>
                </div>
                @else
                    <input type="hidden" name="receipt_scope" value="native">
                @endif
                <div class="min-w-0 sm:col-span-2">
                    <label for="rma-search" class="form-label">Order reference or receipt number</label>
                    <input id="rma-search" name="q" type="search" value="{{ $search }}" maxlength="191" placeholder="e.g. ORD-20261009-00001A" class="form-control text-base placeholder:text-slate-600 w-full min-h-11" />
                </div>
                <div class="flex flex-wrap gap-3 sm:col-span-2">
                    <button type="submit" class="btn-primary min-h-11">Find order</button>
                    @if ($search !== '')
                        <a href="{{ route('app.rma.index') }}" class="btn-secondary min-h-11">Clear</a>
                    @endif
                </div>
            </form>
        </section>

        @if ($search !== '')
        <section class="surface-panel p-4 sm:p-6" aria-labelledby="receipts-heading">
            <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2 id="receipts-heading" class="section-heading">Order lookup</h2>
                    <p class="section-description">{{ $sales->total() === 1 ? 'One matching order' : 'No matching order' }}</p>
                </div>
            </div>

            <div class="space-y-4">
                @forelse ($sales as $sale)
                    <article class="rounded-xl border border-slate-200 bg-white p-4" aria-labelledby="receipt-{{ $sale->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-200 pb-3">
                            <div>
                                <h3 id="receipt-{{ $sale->id }}" class="break-all font-semibold text-slate-900">{{ $sale->order_reference }}</h3>
                                <p class="mt-1 text-sm text-slate-700">Receipt #{{ $sale->id }} · {{ $sale->purchaser_name ?? $sale->customer?->name ?? 'Walk-in' }}</p>
                                @if (request('receipt_scope') === 'imported')
                                    <p class="mt-1 break-words text-sm text-slate-700">Original receipt {{ $search }} · {{ request('source_system') }}</p>
                                @endif
                            </div>
                            <div class="text-sm text-slate-700 sm:text-right">
                                <p>Purchased / cash paid {{ $sale->saleTime()?->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</p>
                                <p>Saved in MTP {{ $sale->created_at?->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</p>
                            </div>
                        </div>
                        <dl class="mt-3 grid gap-3 rounded-lg bg-slate-50 p-3 text-sm sm:grid-cols-3">
                            <div><dt class="text-slate-600">Recorded by</dt><dd class="font-medium text-slate-900">{{ $sale->cashier?->name ?? 'Former staff member' }}</dd></div>
                            <div><dt class="text-slate-600">Paid</dt><dd class="font-semibold tabular-nums text-slate-900">₱{{ number_format($sale->total_amount, 2) }}</dd></div>
                            <div><dt class="text-slate-600">Payment method</dt><dd class="font-medium text-slate-900">{{ ucfirst($sale->payment_method) }}</dd></div>
                        </dl>
                        <div class="mt-3 space-y-3">
                            @foreach ($sale->items as $item)
                                @php
                                    $claimed = $item->claims->where('status', '!=', 'rejected')->sum('quantity');
                                    $remaining = max(0, $item->quantity - $claimed);
                                @endphp
                                <div class="grid min-w-0 gap-3 border-b border-slate-100 pb-3 last:border-0 last:pb-0">
                                    <div>
                                        <p class="font-medium text-slate-900">{{ $item->name }} <span class="font-normal text-slate-600">× {{ $item->quantity }}</span></p>
                                        @if ($claimed > 0)
                                            <p class="mt-1 text-sm text-slate-600">{{ $claimed }} {{ $claimed === 1 ? 'unit' : 'units' }} already claimed · {{ $remaining }} remaining</p>
                                        @endif
                                    </div>
                                    @if ($remaining > 0)
                                        @if ($intakeEnabled ?? false)
                                        @php
                                            $isSubmittedItem = (string) old('sale_item_id') === (string) $item->id;
                                            $submissionUuid = $isSubmittedItem ? old('submission_uuid', (string) Illuminate\Support\Str::uuid()) : (string) Illuminate\Support\Str::uuid();
                                            $intakeValue = fn (string $field) => $isSubmittedItem ? old($field) : null;
                                        @endphp
                                        <details class="min-w-0" @if ($isSubmittedItem && $errors->any()) open @endif>
                                            <summary class="inline-flex min-h-11 cursor-pointer items-center rounded-lg px-3 font-semibold text-teal-700 underline underline-offset-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">File a claim for this item</summary>
                                        <form method="POST" action="{{ route('app.rma.store') }}" data-confirm-title="File warranty claim?" data-confirm-message="The shop has checked this purchase and supplier warranty. Filing this claim reserves the selected units for review; it does not refund or replace them." class="mt-4 min-w-0 space-y-5">
                                            @csrf
                                            <input type="hidden" name="sale_item_id" value="{{ $item->id }}">
                                            <input type="hidden" name="submission_uuid" value="{{ $submissionUuid }}">
                                            <fieldset class="min-w-0 space-y-4">
                                                <legend class="mb-3 font-semibold text-slate-900">Customer and returned item</legend>
                                                <div class="grid min-w-0 gap-4 sm:grid-cols-2">
                                                    <div class="min-w-0">
                                                        <label for="claimant-name-{{ $item->id }}" class="form-label">Claimant name <span class="font-normal text-slate-600">(optional)</span></label>
                                                        <input id="claimant-name-{{ $item->id }}" name="claimant_name" maxlength="255" autocomplete="name" value="{{ $intakeValue('claimant_name') }}" class="form-control text-base placeholder:text-slate-600 min-h-11 w-full" aria-invalid="{{ $isSubmittedItem && $errors->has('claimant_name') ? 'true' : 'false' }}">
                                                        @if ($isSubmittedItem) @error('claimant_name')<p class="form-error" role="alert">{{ $message }}</p>@enderror @endif
                                                    </div>
                                                    <div class="min-w-0">
                                                        <label for="claimant-contact-{{ $item->id }}" class="form-label">Phone or email <span class="font-normal text-slate-600">(optional)</span></label>
                                                        <input id="claimant-contact-{{ $item->id }}" name="claimant_contact" maxlength="255" value="{{ $intakeValue('claimant_contact') }}" class="form-control text-base placeholder:text-slate-600 min-h-11 w-full" aria-invalid="{{ $isSubmittedItem && $errors->has('claimant_contact') ? 'true' : 'false' }}">
                                                        @if ($isSubmittedItem) @error('claimant_contact')<p class="form-error" role="alert">{{ $message }}</p>@enderror @endif
                                                    </div>
                                                    <div class="min-w-0">
                                                        <label for="claim-serial-{{ $item->id }}" class="form-label">Serial number <span class="font-normal text-slate-600">(optional)</span></label>
                                                        <input id="claim-serial-{{ $item->id }}" name="serial_number" maxlength="255" value="{{ $intakeValue('serial_number') }}" class="form-control text-base placeholder:text-slate-600 min-h-11 w-full" aria-describedby="claim-serial-help-{{ $item->id }}" aria-invalid="{{ $isSubmittedItem && $errors->has('serial_number') ? 'true' : 'false' }}">
                                                        <p id="claim-serial-help-{{ $item->id }}" class="form-help">For a serialized item, file one unit per claim.</p>
                                                        @if ($isSubmittedItem) @error('serial_number')<p class="form-error" role="alert">{{ $message }}</p>@enderror @endif
                                                    </div>
                                            <div>
                                                <label for="claim-quantity-{{ $item->id }}" class="form-label">Units</label>
                                                <input id="claim-quantity-{{ $item->id }}" name="quantity" type="number" min="1" max="{{ $remaining }}" step="1" value="{{ $intakeValue('quantity') ?? 1 }}" required class="form-control text-base placeholder:text-slate-600 min-h-11 w-24" aria-invalid="{{ $isSubmittedItem && $errors->has('quantity') ? 'true' : 'false' }}" />
                                                @if ($isSubmittedItem) @error('quantity')<p class="form-error" role="alert">{{ $message }}</p>@enderror @endif
                                            </div>
                                                </div>
                                            <div class="min-w-0">
                                                <label for="claim-reason-{{ $item->id }}" class="form-label">Issue</label>
                                                <textarea id="claim-reason-{{ $item->id }}" name="reason" rows="2" maxlength="2000" placeholder="Describe the reported defect" required class="form-control text-base placeholder:text-slate-600 w-full" aria-invalid="{{ $isSubmittedItem && $errors->has('reason') ? 'true' : 'false' }}">{{ $intakeValue('reason') }}</textarea>
                                                @if ($isSubmittedItem) @error('reason')<p class="form-error" role="alert">{{ $message }}</p>@enderror @endif
                                            </div>
                                                <div class="min-w-0">
                                                    <label for="claim-intake-{{ $item->id }}" class="form-label">Condition and accessories <span class="font-normal text-slate-600">(optional)</span></label>
                                                    <textarea id="claim-intake-{{ $item->id }}" name="intake_notes" rows="2" maxlength="2000" placeholder="Condition on arrival and anything received with the item" class="form-control text-base placeholder:text-slate-600 w-full" aria-invalid="{{ $isSubmittedItem && $errors->has('intake_notes') ? 'true' : 'false' }}">{{ $intakeValue('intake_notes') }}</textarea>
                                                    @if ($isSubmittedItem) @error('intake_notes')<p class="form-error" role="alert">{{ $message }}</p>@enderror @endif
                                                </div>
                                            </fieldset>
                                            <fieldset class="min-w-0 space-y-3 border-t border-slate-200 pt-4">
                                                <legend class="px-1 font-semibold text-slate-900">Warranty check</legend>
                                                <div class="min-w-0">
                                                    <label for="claim-verification-{{ $item->id }}" class="form-label">Proof and terms checked</label>
                                                    <textarea id="claim-verification-{{ $item->id }}" name="warranty_verification_notes" rows="3" maxlength="2000" required placeholder="Record the receipt, warranty card or supplier terms you checked and why the claim can be filed" class="form-control text-base placeholder:text-slate-600 w-full" aria-invalid="{{ $isSubmittedItem && $errors->has('warranty_verification_notes') ? 'true' : 'false' }}">{{ $intakeValue('warranty_verification_notes') }}</textarea>
                                                    @if ($isSubmittedItem) @error('warranty_verification_notes')<p class="form-error" role="alert">{{ $message }}</p>@enderror @endif
                                                </div>
                                            <label class="flex min-h-11 w-full items-start gap-2 text-sm text-slate-700">
                                                <input type="checkbox" name="warranty_verified" value="1" required @checked($intakeValue('warranty_verified')) class="mt-0.5 h-5 w-5 rounded border-slate-400 text-teal-700">
                                                <span>I checked the purchase and supplier warranty and approve filing this claim.</span>
                                            </label>
                                                @if ($isSubmittedItem) @error('warranty_verified')<p class="form-error" role="alert">{{ $message }}</p>@enderror @error('submission_uuid')<p class="form-error" role="alert">{{ $message }}</p>@enderror @endif
                                            </fieldset>
                                            <button type="submit" class="btn-primary min-h-11">File claim</button>
                                        </form>
                                        </details>
                                        @else
                                            <form method="POST" action="{{ route('app.rma.store') }}" data-confirm-title="File warranty claim?" data-confirm-message="The shop has checked this purchase and supplier warranty. Filing this claim reserves the selected units for review; it does not refund or replace them." class="grid min-w-0 grid-cols-[5rem_minmax(0,1fr)] items-end gap-3">
                                                @csrf
                                                <input type="hidden" name="sale_item_id" value="{{ $item->id }}">
                                                <div>
                                                    <label for="claim-quantity-{{ $item->id }}" class="form-label">Units</label>
                                                    <input id="claim-quantity-{{ $item->id }}" name="quantity" type="number" min="1" max="{{ $remaining }}" step="1" value="1" required class="form-control text-base placeholder:text-slate-600 w-24">
                                                </div>
                                                <div class="min-w-0">
                                                    <label for="claim-reason-{{ $item->id }}" class="form-label">Issue</label>
                                                    <input id="claim-reason-{{ $item->id }}" name="reason" type="text" maxlength="2000" placeholder="Describe the defect" required class="form-control text-base placeholder:text-slate-600 w-full">
                                                </div>
                                                <label class="col-span-2 flex min-h-11 w-full items-start gap-2 text-sm text-slate-700">
                                                    <input type="checkbox" name="warranty_verified" value="1" required class="mt-0.5 h-5 w-5 rounded border-slate-400 text-teal-700">
                                                    <span>I checked the purchase and supplier warranty and approve filing this claim.</span>
                                                </label>
                                                <button type="submit" class="btn-primary col-span-2 min-h-11 justify-self-start">File claim</button>
                                            </form>
                                        @endif
                                    @else
                                        <p class="text-sm text-slate-600">All units have claims.</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </article>
                @empty
                    <div class="py-10 text-center">
                        <h3 class="font-semibold text-slate-900">No receipts found</h3>
                        <p class="mt-1 text-sm text-slate-600">Check the order reference or older receipt number and try again.</p>
                    </div>
                @endforelse
            </div>
            @if ($sales->hasPages())
                <div class="mt-5">{{ $sales->withQueryString()->links() }}</div>
            @endif
        </section>
        @endif
        </div>

        <section class="surface-panel min-w-0 p-4 sm:p-6" aria-labelledby="claims-heading">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2 id="claims-heading" class="section-heading scroll-mt-6">Claims to manage</h2>
                    <p class="section-description">{{ number_format($claims->total()) }} {{ $claims->total() === 1 ? 'claim' : 'claims' }} · Open a claim to update its customer outcome or manufacturer review.</p>
                </div>
            </div>
            <form method="GET" action="{{ route('app.rma.index') }}#claims-heading" class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    @if (request('q'))
                        <input type="hidden" name="q" value="{{ request('q') }}">
                        <input type="hidden" name="receipt_scope" value="{{ request('receipt_scope', 'native') }}">
                        <input type="hidden" name="source_system" value="{{ request('source_system') }}">
                    @endif
                    <div>
                        <label for="rma-claim-search" class="form-label">Claim, order, purchaser, or item</label>
                        <input id="rma-claim-search" name="claim_q" type="search" maxlength="150" value="{{ request('claim_q') }}" class="form-control text-base placeholder:text-slate-600 w-full min-h-11" placeholder="Find an existing claim">
                    </div>
                    <div>
                        <label for="rma-status" class="form-label">Customer outcome</label>
                        <select id="rma-status" name="status" class="form-control text-base placeholder:text-slate-600 w-full min-h-11">
                            <option value="">All outcomes</option>
                            @foreach (['pending' => 'Pending', 'rejected' => 'Rejected', 'refunded' => 'Refunded', 'replaced' => 'Replaced'] as $value => $label)
                                <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="rma-manufacturer-status" class="form-label">Manufacturer review</label>
                        <select id="rma-manufacturer-status" name="manufacturer_status" class="form-control text-base placeholder:text-slate-600 w-full min-h-11">
                            <option value="">All reviews</option>
                            @foreach (['not_sent' => 'Not sent', 'awaiting_review' => 'Awaiting review', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $value => $label)
                                <option value="{{ $value }}" @selected(request('manufacturer_status') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="rma-sort" class="form-label">Sort</label>
                        <select id="rma-sort" name="sort" class="form-control text-base placeholder:text-slate-600 w-full min-h-11">
                            <option value="newest" @selected(request('sort', 'newest') === 'newest')>Newest first</option>
                            <option value="oldest" @selected(request('sort') === 'oldest')>Oldest first</option>
                        </select>
                    </div>
                    <div>
                        <label for="rma-per-page" class="form-label">Per page</label>
                        <select id="rma-per-page" name="claims_per_page" class="form-control text-base placeholder:text-slate-600 w-full min-h-11">
                            @foreach ([10, 15, 25, 50] as $count)
                                <option value="{{ $count }}" @selected((int) request('claims_per_page', 10) === $count)>{{ $count }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="sm:col-span-2 flex flex-wrap items-end gap-2 xl:col-span-3">
                        <button type="submit" class="btn-secondary min-h-11">Apply filters</button>
                        @if (request()->filled('claim_q') || request()->filled('status') || request()->filled('manufacturer_status') || request()->filled('sort') || request()->filled('claims_per_page'))
                            <a href="{{ route('app.rma.index', request('q') ? ['q' => request('q'), 'receipt_scope' => request('receipt_scope', 'native'), 'source_system' => request('source_system')] : []) }}" class="btn-ghost min-h-11 inline-flex items-center">Clear filters</a>
                        @endif
                    </div>
            </form>
            <div class="mt-5 h-[28rem] space-y-3 overflow-y-auto overscroll-contain pr-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-600" tabindex="0" role="region" aria-label="Warranty claims">
                        @forelse ($claims as $claim)
                            @php
                                $statusClass = match ($claim->status) {
                                    'pending' => 'bg-amber-100 text-amber-900',
                                    'rejected' => 'bg-rose-100 text-rose-900',
                                    default => 'bg-emerald-100 text-emerald-900',
                                };
                            @endphp
                            <article class="rounded-lg border border-slate-200 p-4">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <p class="font-semibold text-slate-900">Claim #{{ $claim->id }}</p>
                                    <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold {{ $statusClass }}">{{ ucfirst($claim->status) }}</span>
                                </div>
                                <p class="mt-2 break-words font-medium text-slate-900">{{ $claim->item->name }} × {{ $claim->quantity }}</p>
                                <p class="mt-1 break-all text-xs text-slate-600">{{ $claim->item->sale->order_reference }}</p>
                                <p class="mt-1 text-sm text-slate-700">{{ $claim->item->sale->purchaser_name ?? $claim->item->sale->customer?->name ?? 'Walk-in' }}</p>
                                <div class="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-3">
                                    <p class="text-sm text-slate-600">Manufacturer: <span class="font-medium text-slate-900">{{ match ($claim->manufacturer_status) { 'awaiting_review' => 'Awaiting review', 'approved' => 'Approved', 'rejected' => 'Rejected', default => 'Not sent' } }}</span></p>
                                    <a href="{{ route('app.rma.show', $claim) }}" class="btn-secondary">Open claim</a>
                                </div>
                            </article>
                        @empty
                            <p class="rounded-lg bg-slate-50 px-4 py-6 text-sm text-slate-600">No claims match these filters. Find an order to file a claim.</p>
                        @endforelse
            </div>
            <div class="mt-4 border-t border-slate-200 pt-4">
                <x-analytics-pagination :paginator="$claims" label="Warranty claim pages" :show-controls="true" />
            </div>
        </section>
        </div>
    </div>
</x-layouts.app>

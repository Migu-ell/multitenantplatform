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
            <p class="section-description">Use the order reference or receipt number to check the purchase date and file a claim.</p>
            <form method="GET" action="{{ route('app.rma.index') }}" role="search" class="mt-4 grid gap-4 sm:grid-cols-2">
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
                            </div>
                            <div class="text-sm text-slate-700 sm:text-right">
                                <p>Purchased {{ $sale->saleTime()?->setTimezone('Asia/Manila')->format('M j, Y · g:i A') }}</p>
                            </div>
                        </div>
                        <p class="mt-3 text-sm text-slate-700">Original payment <span class="font-semibold tabular-nums text-slate-900">₱{{ number_format($sale->total_amount, 2) }}</span></p>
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
                                        @php
                                            $isSubmittedItem = (string) old('sale_item_id') === (string) $item->id;
                                            $submissionUuid = $isSubmittedItem ? old('submission_uuid', (string) Illuminate\Support\Str::uuid()) : (string) Illuminate\Support\Str::uuid();
                                            $intakeValue = fn (string $field) => $isSubmittedItem ? old($field) : null;
                                        @endphp
                                        <details class="min-w-0" @if ($isSubmittedItem && $errors->any()) open @endif>
                                            <summary class="inline-flex min-h-11 cursor-pointer items-center rounded-lg px-3 font-semibold text-teal-700 underline underline-offset-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">File a claim for this item</summary>
                                        <form method="POST" action="{{ route('app.rma.store') }}" data-confirm-title="File warranty claim?" data-confirm-message="File a pending claim for this item after checking the purchase and warranty policy." class="mt-4 min-w-0 space-y-4">
                                            @csrf
                                            <input type="hidden" name="sale_item_id" value="{{ $item->id }}">
                                            <input type="hidden" name="submission_uuid" value="{{ $submissionUuid }}">
                                            <div>
                                                <label for="claim-quantity-{{ $item->id }}" class="form-label">Units</label>
                                                <input id="claim-quantity-{{ $item->id }}" name="quantity" type="number" min="1" max="{{ $remaining }}" step="1" value="{{ $intakeValue('quantity') ?? 1 }}" required class="form-control text-base placeholder:text-slate-600 min-h-11 w-24" aria-invalid="{{ $isSubmittedItem && $errors->has('quantity') ? 'true' : 'false' }}" />
                                                @if ($isSubmittedItem) @error('quantity')<p class="form-error" role="alert">{{ $message }}</p>@enderror @endif
                                            </div>
                                            <div class="min-w-0">
                                                <label for="claim-reason-{{ $item->id }}" class="form-label">Issue and notes</label>
                                                <textarea id="claim-reason-{{ $item->id }}" name="reason" rows="3" maxlength="2000" placeholder="Describe the issue and any details that matter" required class="form-control text-base placeholder:text-slate-600 w-full" aria-invalid="{{ $isSubmittedItem && $errors->has('reason') ? 'true' : 'false' }}">{{ $intakeValue('reason') }}</textarea>
                                                @if ($isSubmittedItem) @error('reason')<p class="form-error" role="alert">{{ $message }}</p>@enderror @endif
                                            </div>
                                            <label class="flex min-h-11 w-full items-start gap-2 text-sm text-slate-700">
                                                <input type="checkbox" name="warranty_verified" value="1" required @checked($intakeValue('warranty_verified')) class="mt-0.5 h-5 w-5 rounded border-slate-400 text-teal-700">
                                                <span>I checked the purchase date and warranty policy.</span>
                                            </label>
                                            @if ($isSubmittedItem) @error('warranty_verified')<p class="form-error" role="alert">{{ $message }}</p>@enderror @error('submission_uuid')<p class="form-error" role="alert">{{ $message }}</p>@enderror @endif
                                            <button type="submit" class="btn-primary min-h-11">File claim</button>
                                        </form>
                                        </details>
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
            <x-active-filters :clear-url="route('app.rma.index', ['q' => $search ?: null]).'#claims-heading'" :fields="['claim_q' => 'Claim search', 'status' => 'Status', 'sort' => 'Sort']" />
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2 id="claims-heading" class="section-heading scroll-mt-6">Claims to manage</h2>
                    <p class="section-description">{{ number_format($claims->total()) }} {{ $claims->total() === 1 ? 'claim' : 'claims' }} · Open a claim to record its outcome.</p>
                </div>
            </div>
            <form method="GET" action="{{ route('app.rma.index') }}#claims-heading" class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    @if ($search !== '')
                        <input type="hidden" name="q" value="{{ $search }}">
                    @endif
                    <div>
                        <label for="rma-claim-search" class="form-label">Claim, order, purchaser, or item</label>
                        <input id="rma-claim-search" name="claim_q" type="search" maxlength="150" value="{{ request('claim_q') }}" class="form-control text-base placeholder:text-slate-600 w-full min-h-11" placeholder="Find an existing claim">
                    </div>
                    <div>
                        <label for="rma-status" class="form-label">Status</label>
                        <select id="rma-status" name="status" class="form-control text-base placeholder:text-slate-600 w-full min-h-11">
                            <option value="">All statuses</option>
                            @foreach (['pending' => 'Pending', 'rejected' => 'Rejected', 'refunded' => 'Refunded', 'replaced' => 'Replaced'] as $value => $label)
                                <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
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
                    <div class="flex flex-wrap items-end gap-2 sm:col-span-2 lg:col-span-4">
                        <button type="submit" class="btn-secondary min-h-11">Apply filters</button>
                        @if (request()->filled('claim_q') || request()->filled('status') || request()->filled('sort') || request()->filled('claims_per_page'))
                            <a href="{{ route('app.rma.index', $search !== '' ? ['q' => $search] : []) }}" class="btn-ghost min-h-11 inline-flex items-center">Clear filters</a>
                        @endif
                    </div>
            </form>
            <div class="mt-5 space-y-3">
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
                                <div class="mt-3 flex flex-wrap items-center justify-end gap-3 border-t border-slate-200 pt-3">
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

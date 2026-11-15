<x-layouts.app title="New sale" mode="focus">
    <div
        x-data="posSystem({
            products: {{ Illuminate\Support\Js::from($products ?? []) }},
            initialCart: {{ Illuminate\Support\Js::from(old('cart_items', [])) }},
            discount: {{ Illuminate\Support\Js::from(old('discount', '')) }},
            discountType: {{ Illuminate\Support\Js::from(old('discount_type', 'amount')) }},
            customerName: {{ Illuminate\Support\Js::from(old('customer_name', '')) }},
            paymentMethod: {{ Illuminate\Support\Js::from(old('payment_method', 'cash')) }},
            amountPaid: {{ Illuminate\Support\Js::from(old('amount_paid', '')) }},
            ownerKey: {{ Illuminate\Support\Js::from($offlineOwnerKey) }},
            catalogUrl: {{ Illuminate\Support\Js::from(route('app.sales.offline-catalog')) }},
            syncUrl: {{ Illuminate\Support\Js::from(route('app.sales.offline-sync')) }},
            taxBasisPoints: {{ Illuminate\Support\Js::from($taxBasisPoints ?? 0) }},
        })"
        data-offline-owner-key="{{ $offlineOwnerKey }}"
    >
        <form
            x-ref="checkoutForm"
            method="POST"
            action="{{ route('app.sales.store') }}"
            class="grid gap-4 lg:h-[calc(100dvh-9.5rem)] lg:min-h-[32rem] lg:grid-cols-[minmax(0,2fr)_minmax(22rem,1fr)]"
            @submit="beforeSubmit($event)"
            @invalid.capture="handleInvalidSubmission($event)"
            :inert="queueOpen"
        >
            @csrf

            <section
                class="flex min-h-0 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"
                aria-labelledby="product-catalog-heading"
            >
                <header class="border-b border-slate-200 p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3 sm:gap-4">
                        <div>
                            <h1 id="product-catalog-heading" class="text-xl font-bold text-slate-950">
                                New sale
                            </h1>
                            <p class="mt-1 text-sm text-slate-500">
                                Choose products or services to add to the sale.
                            </p>
                        </div>

                        <a href="{{ route('app.sales.index') }}" class="btn-secondary shrink-0">
                            Sales history
                        </a>
                    </div>

                    <a href="#checkout-heading" class="mt-3 inline-flex min-h-11 items-center text-sm font-semibold text-green-700 underline-offset-4 hover:underline lg:hidden">
                        View cart (<span x-text="cart.length"></span>)
                    </a>

                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-green-100 bg-green-50 px-3 py-2" aria-label="Offline POS status">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="status-badge" :class="connectivityClass">
                                    <span x-show="syncing" x-cloak aria-hidden="true">
                                        <x-lucide name="refresh-cw" class="h-4 w-4 animate-spin" />
                                    </span>
                                    <span x-show="! syncing && ! online" x-cloak aria-hidden="true">
                                        <x-lucide name="wifi-off" class="h-4 w-4" />
                                    </span>
                                    <span x-show="! syncing && online" x-cloak aria-hidden="true">
                                        <x-lucide name="wifi" class="h-4 w-4" />
                                    </span>
                                    <span x-text="connectivityLabel"></span>
                                </span>

                                <p class="text-xs text-slate-600" x-text="formatCatalogSync()"></p>
                            </div>

                            <p
                                x-show="syncMessage"
                                x-cloak
                                class="mt-2 text-sm text-slate-800"
                                aria-live="polite"
                                x-text="syncMessage"
                            ></p>
                        </div>

                        <div class="flex flex-wrap gap-2">
                            <button x-show="!storageReady && storageIssue === 'foreign-drafts' && online" x-cloak type="button" class="btn-secondary px-3" :disabled="discardingPreviousCarts" @click="discardPreviousCarts()">Discard previous carts</button>
                            <button x-show="!storageReady" x-cloak type="button" class="btn-secondary px-3" :disabled="discardingPreviousCarts" @click="window.location.reload()">Reload POS</button>
                            <button
                                x-show="online && canSyncHead"
                                x-cloak
                                type="button"
                                class="btn-secondary px-3"
                                :disabled="syncing"
                                @click="syncQueue()"
                            >
                                <x-lucide name="refresh-cw" class="h-4 w-4" />
                                <span x-text="syncing ? 'Syncing…' : 'Sync now'"></span>
                            </button>

                            <button
                                x-ref="queueButton"
                                x-show="storageReady"
                                x-cloak
                                type="button"
                                class="btn-secondary px-3"
                                @click="openQueue()"
                                :aria-label="`Offline queue: ${pendingCount} pending, ${reviewCount} need review`"
                            >
                                <x-lucide name="database" class="h-4 w-4" />
                                <span>
                                    Offline sales
                                    <span class="tabular-data" x-text="queueCount"></span>
                                </span>
                            </button>
                        </div>
                    </div>

                    <div class="mt-4">
                        <label for="product-search" class="sr-only">Search products</label>
                        <div class="relative">
                            <input
                                id="product-search"
                                x-ref="productSearch"
                                x-model="searchQuery"
                                type="search"
                                class="form-control w-full pr-10 placeholder:text-slate-600"
                                placeholder="Search by name or SKU"
                                autocomplete="off"
                            >
                            <x-lucide name="search" class="pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
                        </div>
                    </div>
                </header>

                <div class="max-h-72 min-h-0 overflow-y-auto p-4 lg:max-h-none lg:flex-1">
                    <x-form-errors
                        title="The sale was not completed. Review these details:"
                        :link-fields="false"
                    />

                    <div
                        x-show="clientError"
                        x-cloak
                        x-ref="clientError"
                        role="alert"
                        tabindex="-1"
                        class="alert alert-danger mb-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                        x-text="clientError"
                    ></div>

                    <div
                        x-show="queuedReference"
                        x-cloak
                        role="status"
                        class="alert alert-success mb-4"
                    >
                        <p class="font-semibold" x-text="confirmedReceiptUrl ? 'Cash sale confirmed' : 'Cash sale saved on this device'"></p>
                        <div x-show="lastCashReceipt" class="mt-3 border-b border-emerald-300 pb-3">
                            <p class="text-sm font-semibold">Change</p>
                            <p class="mt-1 text-3xl font-bold tabular-nums" x-text="lastCashReceipt?.change"></p>
                            <p class="mt-1 text-sm" x-text="`Cash received ${lastCashReceipt?.paid} · Total ${lastCashReceipt?.total}`"></p>
                        </div>
                        <p x-show="! confirmedReceiptUrl" class="mt-1">
                            Offline reference:
                            <span class="font-semibold tabular-data" x-text="shortReference({ client_operation_id: queuedReference })"></span>.
                            Keep this browser’s data until the sale syncs.
                        </p>
                        <div x-show="confirmedReceiptUrl" x-cloak class="mt-2">
                            <p>Receipt <span class="font-semibold tabular-data" x-text="confirmedReceiptReference"></span> is ready.</p>
                            <a x-show="online" x-cloak :href="confirmedReceiptUrl" target="_blank" rel="noopener" class="mt-2 inline-flex min-h-11 items-center font-semibold text-green-800 underline underline-offset-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-800">View receipt / Print</a>
                            <p x-show="! online" class="mt-1">Reconnect to view the final receipt.</p>
                        </div>
                    </div>

                    <div
                        x-show="catalogCartNotice"
                        x-cloak
                        role="alert"
                        tabindex="-1"
                        class="alert alert-warning mb-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                        x-text="catalogCartNotice"
                    ></div>

                    <div
                        x-show="filteredProducts.length > 0"
                        class="grid grid-cols-1 gap-3 min-[480px]:grid-cols-2 lg:gap-4"
                    >
                        <template x-for="product in filteredProducts" :key="product.id">
                            <button
                                type="button"
                                class="flex min-h-32 flex-col items-start rounded-2xl border border-slate-200 bg-white p-4 text-left transition hover:border-green-400 hover:shadow-sm disabled:cursor-not-allowed disabled:opacity-60 lg:min-h-40"
                                :disabled="!canAddProduct(product)"
                                @click="addToCart(product)"
                            >
                                <span class="mb-2 flex h-12 w-full items-center justify-center rounded-xl bg-slate-100 text-slate-400 lg:h-20" aria-hidden="true">
                                    <x-lucide name="package" class="h-7 w-7" />
                                </span>
                                <span class="line-clamp-2 text-sm font-semibold text-slate-950" x-text="product.name"></span>
                                <span
                                    class="mt-1 max-w-full truncate text-xs text-slate-500"
                                    x-text="`SKU: ${product.sku || 'No SKU'}`"
                                ></span>
                                <span class="mt-auto flex w-full flex-wrap items-end justify-between gap-1 pt-3">
                                    <span class="font-bold tabular-data text-green-700" x-text="formatMoney(product.priceCents)"></span>
                                    <span
                                        class="text-xs"
                                        :class="product.tracksStock && product.stock < 1 ? 'text-red-600' : 'text-slate-500'"
                                        x-text="productAvailability(product)"
                                    ></span>
                                </span>
                            </button>
                        </template>
                    </div>

                    <div
                        x-show="filteredProducts.length === 0"
                        x-cloak
                        class="py-12 text-center text-slate-500"
                    >
                        <x-lucide name="search" class="mx-auto mb-2 h-8 w-8" aria-hidden="true" />
                        <p>No matching products or services</p>
                        <p class="mt-1 text-sm">Try a different product name or SKU.</p>
                    </div>
                </div>

                <footer class="border-t border-slate-200 px-5 py-3 text-xs text-slate-500">
                    Prices and available stock are checked when the sale is recorded or synced.
                </footer>
            </section>

            <section
                class="flex min-h-0 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"
                aria-labelledby="checkout-heading"
            >
                <header class="border-b border-green-100 bg-green-50 p-4">
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 id="checkout-heading" class="font-bold text-slate-950">Shopping Cart</h2>
                        <p class="text-sm text-slate-500" aria-live="polite">
                            <span x-text="cart.length"></span>
                            <span x-text="cart.length === 1 ? 'product' : 'products'"></span>
                        </p>
                    </div>
                    <a href="#product-catalog-heading" class="mt-2 inline-flex min-h-11 items-center text-sm font-semibold text-green-700 underline-offset-4 hover:underline lg:hidden">
                        Browse products
                    </a>
                </header>

                <div class="min-h-0 flex-1 overflow-y-auto">
                    <div x-show="cart.length === 0" class="px-4 py-12 text-center text-slate-500">
                        <x-lucide name="shopping-cart" class="mx-auto mb-2 h-8 w-8" aria-hidden="true" />
                        <p>No items added</p>
                        <p class="mt-1 text-sm">Choose a product or service to begin.</p>
                    </div>

                    <div x-show="cart.length > 0" class="space-y-2 p-4">
                        <template x-for="(item, index) in cart" :key="item.id">
                            <article class="rounded-2xl border border-slate-200 bg-slate-50 p-3">
                                <input
                                    type="hidden"
                                    :name="`cart_items[${index}][id]`"
                                    :value="item.id"
                                >
                                <input
                                    type="hidden"
                                    :name="`cart_items[${index}][quantity]`"
                                    :value="item.quantity"
                                >

                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <h3 class="truncate text-sm font-medium text-slate-950" x-text="item.name"></h3>
                                        <p class="text-xs text-slate-500" x-text="`Selling unit: ${item.uom || 'Not set'}`"></p>
                                        <p class="mt-1 text-xs text-slate-500">
                                            <span x-text="formatMoney(item.priceCents)"></span>
                                            <span aria-hidden="true"> × </span>
                                            <span x-text="item.quantity"></span>
                                        </p>
                                    </div>

                                    <p
                                        class="shrink-0 text-sm font-semibold tabular-data text-slate-950"
                                        x-text="formatMoney(item.priceCents * item.quantity)"
                                    ></p>
                                </div>

                                <div class="mt-3 flex items-center justify-between gap-3">
                                    <div class="flex items-center gap-1">
                                        <button
                                            type="button"
                                            class="inline-flex h-11 w-11 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-700 transition hover:bg-slate-100 disabled:opacity-50"
                                            :disabled="item.quantity <= 1"
                                            :aria-label="`Decrease quantity of ${item.name}`"
                                            @click="decrementQuantity(item.id)"
                                        >
                                            <span aria-hidden="true">−</span>
                                        </button>

                                        <label class="sr-only" :for="`cart-quantity-${item.id}`">
                                            Quantity
                                        </label>
                                        <input
                                            :id="`cart-quantity-${item.id}`"
                                            x-on:wheel.prevent
                                            type="number"
                                            inputmode="numeric"
                                            min="1"
                                            :max="availableStock(item)"
                                            :value="item.quantity"
                                            class="form-control w-16 px-2 text-center tabular-data"
                                            :aria-label="`Quantity of ${item.name}`"
                                            @change="setQuantity(item.id, $event.target.value); $event.target.value = item.quantity"
                                        >

                                        <button
                                            type="button"
                                            class="inline-flex h-11 w-11 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-700 transition hover:bg-slate-100 disabled:opacity-50"
                                            :disabled="item.quantity >= availableStock(item)"
                                            :aria-label="`Increase quantity of ${item.name}`"
                                            @click="incrementQuantity(item.id)"
                                        >
                                            <span aria-hidden="true">+</span>
                                        </button>
                                    </div>

                                    <button
                                        type="button"
                                        class="inline-flex h-11 w-11 items-center justify-center rounded-lg text-red-600 transition hover:bg-red-50 hover:text-red-800"
                                        :aria-label="`Remove ${item.name} from cart`"
                                        @click="removeFromCart(item.id)"
                                    >
                                        <x-lucide name="trash-2" class="h-4 w-4" aria-hidden="true" />
                                    </button>
                                </div>

                                <div x-show="item.tracksStock" class="mt-3 space-y-2 border-t border-slate-200 pt-3">
                                    <p class="text-sm font-medium text-slate-900">Actual deliveries picked</p>
                                    <p class="text-xs text-slate-600">Choose quantities from the goods on the shelf. A suggestion needs your confirmation.</p>
                                    <p class="text-sm text-slate-800" x-text="(item.delivery_allocations || []).map(pick => `Delivery #${pick.delivery_id}: ${pick.quantity}`).join(' · ') || 'No deliveries selected'"></p>
                                    <button type="button" class="btn-secondary min-h-11 px-3 text-sm" @click="suggestPicks(item)" x-text="item.tracksExpiry ? 'Suggest earliest expiry' : 'Suggest oldest received'"></button>
                                    <template x-for="delivery in deliveryChoices(item)" :key="delivery.id">
                                        <div class="space-y-2 text-sm text-slate-800">
                                            <span class="block min-w-0"><span class="block" x-text="deliveryDescription(item, delivery)"></span><span class="block text-xs" x-text="delivery.blocked || `${delivery.available} available after saved sales`"></span></span>
                                            <div class="inline-flex items-center gap-2">
                                                <button type="button" class="btn-secondary inline-flex h-11 w-11 items-center justify-center p-0" :aria-label="`Decrease quantity picked from delivery ${delivery.id} for ${item.name}`" :disabled="submitting || Boolean(delivery.blocked) || pickedQuantity(item, delivery.id) <= 0" @click="adjustDeliveryQuantity(item, delivery.id, -1)">−</button>
                                                <input type="number" min="0" step="1" :max="delivery.available" :disabled="submitting || Boolean(delivery.blocked) || delivery.available <= 0" :aria-label="`Quantity picked from delivery ${delivery.id} for ${item.name}`" :value="pickedQuantity(item, delivery.id)" @change="setDeliveryQuantity(item, delivery.id, $event.target.value)" class="form-control min-h-11 w-16 px-2 text-center">
                                                <button type="button" class="btn-secondary inline-flex h-11 w-11 items-center justify-center p-0" :aria-label="`Increase quantity picked from delivery ${delivery.id} for ${item.name}`" :disabled="submitting || Boolean(delivery.blocked) || pickedQuantity(item, delivery.id) >= delivery.available" @click="adjustDeliveryQuantity(item, delivery.id, 1)">+</button>
                                            </div>
                                        </div>
                                    </template>
                                    <p x-show="deliveryError(item)" x-text="deliveryError(item)" class="text-sm text-red-800" role="status"></p>
                                    <label class="flex min-h-11 items-center gap-2 text-sm text-slate-800"><input type="checkbox" x-model="item.deliveriesConfirmed" :disabled="Boolean(deliveryError(item))"><span>I checked these delivery quantities against the goods picked.</span></label>
                                    <template x-for="(pick, pickIndex) in (item.delivery_allocations || [])" :key="pick.delivery_id">
                                        <span><input type="hidden" :name="`cart_items[${index}][delivery_allocations][${pickIndex}][delivery_id]`" :value="pick.delivery_id"><input type="hidden" :name="`cart_items[${index}][delivery_allocations][${pickIndex}][quantity]`" :value="pick.quantity"></span>
                                    </template>
                                </div>
                            </article>
                        </template>
                    </div>
                    <div class="space-y-3 border-t border-slate-200 bg-slate-50 p-4">
                        <dl class="space-y-2 text-sm">
                            <div class="flex items-center justify-between gap-4">
                                <dt class="text-slate-500">Subtotal</dt>
                                <dd class="font-semibold tabular-data text-slate-950" x-text="formatMoney(subtotalCents)"></dd>
                            </div>
                            <div x-show="discountCents > 0" x-cloak class="flex items-center justify-between gap-4">
                                <dt class="text-slate-500">Discount applied</dt>
                                <dd class="font-semibold tabular-data text-slate-950" x-text="`−${formatMoney(discountCents)}`"></dd>
                            </div>
                            <div class="flex items-center justify-between gap-4 border-t border-slate-300 pt-2">
                                <dt class="font-bold text-slate-950">Total</dt>
                                <dd class="text-lg font-bold tabular-data text-green-700" x-text="formatMoney(totalCents)"></dd>
                            </div>
                        </dl>

                        <div class="mt-4">
                            <label for="customer-name" class="form-label">Customer name (optional)</label>
                            <input id="customer-name" name="customer_name" x-model="customerName" maxlength="255" type="text" class="form-control w-full" placeholder="Walk-in">
                        </div>
                        <div class="mt-4">
                            <div class="flex items-center justify-between gap-3">
                                <label for="discount" class="form-label mb-0">Discount</label>
                                <select x-model="discountType" name="discount_type" aria-label="Discount type" class="form-control w-40 py-2" @change="clearClientError()">
                                    <option value="amount">Fixed amount (₱)</option>
                                    <option value="percent">Percentage (%)</option>
                                </select>
                            </div>
                            <input
                                id="discount"
                                x-on:wheel.prevent
                                x-ref="discount"
                                x-model="discount"
                                name="discount"
                                type="number"
                                inputmode="decimal"
                                min="0"
                                step="0.01"
                                :max="discountType === 'percent' ? 100 : 99999999.99"
                                class="form-control mt-2 w-full tabular-data"
                                placeholder="0.00"
                                :aria-invalid="(discountInvalid || {{ $errors->has('discount') ? 'true' : 'false' }}).toString()"
                                aria-describedby="discount-guidance discount-error"
                                @input="clearClientError()"
                            >
                            <p id="discount-guidance" class="form-help" x-text="discountType === 'percent' ? 'Enter 0–100% of the item subtotal.' : 'Enter a peso amount up to the subtotal, or leave blank.'">
                            </p>
                            <p
                                x-show="discount !== '' && discountInvalid"
                                x-cloak
                                id="discount-error"
                                class="form-error"
                                x-text="discountErrorMessage"
                            >
                                Enter a valid discount that does not exceed the subtotal.
                            </p>
                            @error('discount')
                                <p class="form-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <fieldset class="mt-4">
                            <legend class="form-label">Payment method</legend>
                            <div class="mt-2 grid grid-cols-3 gap-2">
                                @foreach (['cash' => 'Cash'] as $value => $label)
                                    <div>
                                        <input
                                            id="payment-{{ $value }}"
                                            x-model="paymentMethod"
                                            name="payment_method"
                                            type="radio"
                                            value="{{ $value }}"
                                            :disabled="! online && {{ $value !== 'cash' ? 'true' : 'false' }}"
                                            class="peer sr-only"
                                            @change="clearClientError()"
                                        >
                                        <label
                                            for="payment-{{ $value }}"
                                            class="flex min-h-11 items-center justify-center rounded-xl border border-slate-200 bg-white px-2 text-sm font-medium text-slate-700 transition hover:bg-slate-100 peer-checked:border-green-600 peer-checked:bg-green-50 peer-checked:text-green-800 peer-disabled:cursor-not-allowed peer-disabled:opacity-50 peer-focus-visible:outline peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-green-600"
                                        >
                                            {{ $label }}
                                        </label>
                                    </div>
                                @endforeach
                            </div>
                            <p class="form-help">
                                Only cash payments are supported.
                            </p>
                            @error('payment_method')
                                <p class="form-error">{{ $message }}</p>
                            @enderror
                        </fieldset>

                        <div class="mt-4">
                            <div x-show="paymentMethod === 'cash'">
                                <label for="amount-paid" class="form-label">Amount paid</label>
                                <input
                                    id="amount-paid"
                                    x-on:wheel.prevent
                                    x-ref="amountPaid"
                                    x-model="amountPaid"
                                    :name="paymentMethod === 'cash' ? 'amount_paid' : null"
                                    :disabled="paymentMethod !== 'cash'"
                                    :required="paymentMethod === 'cash'"
                                    type="number"
                                    inputmode="decimal"
                                    min="0"
                                    max="99999999.99"
                                    step="0.01"
                                    class="form-control mt-2 w-full tabular-data"
                                    placeholder="0.00"
                                    :aria-invalid="({{ $errors->has('amount_paid') ? 'true' : 'false' }} || (amountPaid !== '' && (parsedAmountPaidCents === null || parsedAmountPaidCents < totalCents))).toString()"
                                    aria-describedby="amount-paid-guidance amount-paid-error"
                                    @input="clearClientError()"
                                >
                                <p id="amount-paid-guidance" class="form-help">
                                    Cash payment must cover the total.
                                </p>
                                <p
                                    x-show="amountPaid !== '' && (parsedAmountPaidCents === null || parsedAmountPaidCents < totalCents)"
                                    x-cloak
                                    id="amount-paid-error"
                                    class="form-error"
                                >
                                    Enter a valid amount that covers the total.
                                </p>
                                <div
                                    x-show="parsedAmountPaidCents !== null && parsedAmountPaidCents >= totalCents"
                                    class="mt-3 rounded-control bg-success-soft px-4 py-4 text-success"
                                    aria-live="polite"
                                >
                                    <p class="text-sm font-semibold">Change</p>
                                    <p class="mt-1 text-3xl font-bold tabular-data" x-text="formatMoney(changeCents)"></p>
                                </div>
                            </div>

                            @error('amount_paid')
                                <p class="form-error">{{ $message }}</p>
                            @enderror
                        </div>

                        @error('cart_items')
                            <p class="form-error mt-4">{{ $message }}</p>
                        @enderror

                        <div class="mt-4 grid grid-cols-2 gap-3">
                            <button
                                type="button"
                                class="min-h-11 flex-1 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50"
                                :disabled="cart.length === 0 || submitting"
                                @click="clearCart()"
                            >
                                Clear cart
                            </button>
                            <button
                                type="button"
                                class="min-h-11 flex-1 rounded-xl bg-green-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-50"
                                :disabled="cart.length === 0 || submitting"
                                @click="$refs.checkoutForm.requestSubmit()"
                                x-text="submitting ? (online ? 'Completing…' : 'Saving…') : (online ? 'Complete sale' : 'Save offline sale')"
                            ></button>
                        </div>
                    </div>
                </div>
            </section>
        </form>

        <div
            x-show="queueOpen"
            x-cloak
            class="fixed inset-0 z-modal flex items-center justify-center p-4"
            @keydown.escape.window="if (queueOpen) { $event.preventDefault(); closeQueue(); }"
        >
            <button
                type="button"
                class="absolute inset-0 bg-slate-950/60"
                aria-label="Close offline queue"
                @click="closeQueue()"
            ></button>

            <section
                x-trap.noscroll="queueOpen"
                role="dialog"
                aria-modal="true"
                aria-labelledby="offline-queue-title"
                aria-describedby="offline-queue-description"
                class="relative z-modal flex max-h-[min(44rem,calc(100dvh-2rem))] w-full max-w-2xl flex-col overflow-hidden rounded-overlay bg-surface shadow-overlay"
            >
                <header class="flex items-start justify-between gap-4 border-b border-divider px-5 py-4">
                    <div>
                        <h2 id="offline-queue-title" class="text-app-title text-ink">Offline sale queue</h2>
                        <p id="offline-queue-description" class="mt-1 text-app-body-sm text-ink-muted">
                            Saved sales sync in order. You can log out after every sale has synced and stock has refreshed.
                        </p>
                    </div>

                    <button
                        x-ref="queueClose"
                        type="button"
                        class="btn-icon shrink-0"
                        aria-label="Close offline queue"
                        @click="closeQueue()"
                    >
                        <x-lucide name="x" class="h-5 w-5" />
                    </button>
                </header>

                <div class="min-h-0 flex-1 overflow-y-auto">
                    <div x-show="queueCount === 0" class="empty-state m-5">
                        <x-lucide name="circle-check" class="mx-auto h-8 w-8 text-success" />
                        <p class="empty-state-title mt-3">No offline sales to review</p>
                        <p class="empty-state-copy">No saved sales are waiting to sync or review.</p>
                    </div>

                    <div x-show="queueCount > 0" class="divide-y divide-divider">
                        <template x-for="operation in outbox" :key="operation.client_operation_id">
                            <article class="px-5 py-4">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div>
                                        <h3 class="text-app-label text-ink">
                                            Offline sale <span class="tabular-data" x-text="shortReference(operation)"></span>
                                        </h3>
                                        <p class="mt-1 text-app-body-sm text-ink-muted" x-text="formatQueuedAt(operation.created_at_local)"></p>
                                    </div>

                                    <span
                                        class="status-badge"
                                        :class="['pending', 'synced-awaiting-catalog'].includes(operation.state) ? 'status-warning' : 'status-danger'"
                                        x-text="operation.state === 'pending' ? 'Pending sync' : (operation.state === 'synced-awaiting-catalog' ? 'Refreshing catalog' : (operation.state === 'blocked' ? 'Blocked' : 'Needs review'))"
                                    ></span>
                                </div>

                                <dl class="mt-3 flex flex-wrap gap-x-6 gap-y-2 text-app-body-sm">
                                    <div class="flex gap-2">
                                        <dt class="text-ink-muted">Items</dt>
                                        <dd class="tabular-data text-ink" x-text="queuedItemCount(operation)"></dd>
                                    </div>
                                    <div class="flex gap-2">
                                        <dt class="text-ink-muted">Cash received</dt>
                                        <dd class="tabular-data text-ink" x-text="queuedAmount(operation)"></dd>
                                    </div>
                                </dl>

                                <details class="mt-3 rounded-lg border border-divider p-3">
                                    <summary class="cursor-pointer text-app-label text-ink">Saved sale details</summary>
                                    <p class="mt-3 break-all text-app-body-sm text-ink-muted">Full offline reference <span x-text="operation.client_operation_id"></span></p>
                                    <p class="mt-1 text-app-body-sm text-ink-muted">Checkout time <span x-text="operation.created_at_local"></span></p>
                                    <p class="mt-1 text-app-body-sm text-ink-muted">Server receipt <span x-text="savedReceiptId(operation)"></span></p>
                                    <ul class="mt-3 space-y-3 text-app-body-sm">
                                        <template x-for="(line, index) in savedSaleLines(operation)" :key="index">
                                            <li class="border-t border-divider pt-2">
                                                <p class="break-words font-medium text-ink" x-text="line.name"></p>
                                                <p x-text="`Selling unit: ${line.uom}`"></p>
                                                <p class="break-all text-ink-muted">Product ID <span x-text="line.id"></span> · SKU <span x-text="line.sku || 'Not saved'"></span></p>
                                                <p class="text-sm text-ink-muted" x-text="(line.delivery_allocations || []).map(pick => `Delivery #${pick.delivery_id}: ${pick.quantity}`).join(' · ') || 'No delivery picks saved (legacy sale)'"></p>
                                                <p class="tabular-data text-ink">Quantity <span x-text="line.quantity"></span> × <span x-text="line.unitPrice"></span> = <span x-text="line.lineTotal"></span></p>
                                            </li>
                                        </template>
                                    </ul>
                                    <dl class="mt-3 space-y-2 border-t border-divider pt-3 text-app-body-sm">
                                        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Subtotal</dt><dd class="tabular-data text-right" x-text="savedSaleTotals(operation).subtotal"></dd></div>
                                        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Discount (<span x-text="operation.discount_type ?? 'amount'"></span>)</dt><dd class="tabular-data text-right" x-text="savedSaleTotals(operation).discount"></dd></div>
                                        <div x-show="Number(operation.expected_tax_basis_points ?? 1200) > 0" class="flex justify-between gap-3"><dt class="text-ink-muted">Historical tax</dt><dd class="tabular-data text-right" x-text="savedSaleTotals(operation).tax"></dd></div>
                                        <div class="flex justify-between gap-3 font-semibold"><dt>Total</dt><dd class="tabular-data text-right" x-text="savedSaleTotals(operation).total"></dd></div>
                                        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Cash received</dt><dd class="tabular-data text-right" x-text="queuedAmount(operation)"></dd></div>
                                        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Change</dt><dd class="tabular-data text-right" x-text="savedSaleTotals(operation).change"></dd></div>
                                    </dl>
                                </details>

                                <div
                                    x-show="operation.last_error"
                                    class="alert mt-3"
                                    :class="['pending', 'synced-awaiting-catalog'].includes(operation.state) ? 'alert-warning' : 'alert-danger'"
                                >
                                    <p x-text="operation.last_error"></p>
                                    <ul x-show="operation.conflicts?.length" class="mt-2 list-disc space-y-1 pl-5">
                                        <template x-for="conflict in operation.conflicts" :key="`${conflict.type}-${conflict.product_id}`">
                                            <li x-text="conflictMessage(conflict)"></li>
                                        </template>
                                    </ul>
                                </div>

                                <p x-show="['review', 'blocked'].includes(operation.state)" class="mt-3 text-app-body-sm text-ink-muted">
                                    Ask the manager to resolve the issue, then choose Check and retry. The original sale details and checkout time are kept. If it still cannot sync, export the CSV for manual review or keep a JSON backup for support. Later sales wait until this one is resolved.
                                </p>

                                <div class="mt-4 flex flex-wrap justify-end gap-2">
                                    <a
                                        x-show="online && receiptUrlForOperation(operation)"
                                        x-cloak
                                        :href="receiptUrlForOperation(operation)"
                                        target="_blank"
                                        rel="noopener"
                                        class="btn-secondary px-3"
                                    >View receipt / Print</a>
                                    <button
                                        x-show="online && canRetryOperation(operation)"
                                        x-cloak
                                        type="button"
                                        class="btn-secondary px-3"
                                        :disabled="syncing"
                                        @click="retryQueuedSale(operation)"
                                    >
                                        <span x-text="operation.state === 'synced-awaiting-catalog' ? 'Refresh catalog' : (['review', 'blocked'].includes(operation.state) ? 'Check and retry' : 'Retry sync')"></span>
                                    </button>
                                </div>
                            </article>
                        </template>
                    </div>
                </div>

                <footer class="flex flex-wrap items-center justify-between gap-3 border-t border-divider bg-surface-subtle px-5 py-4">
                    <p class="text-app-body-sm text-ink-muted">
                        <span class="tabular-data" x-text="pendingCount"></span> pending ·
                        <span class="tabular-data" x-text="reviewCount"></span> need review
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <button
                            x-show="queueCount > 0"
                            x-cloak
                            type="button"
                            class="btn-secondary"
                            :disabled="!storageReady || exporting"
                            @click="exportQueuedSales('csv')"
                            aria-describedby="offline-export-help"
                            x-text="exporting ? 'Exporting…' : 'Export saved sales (CSV)'"
                        ></button>
                        <button
                            x-show="queueCount > 0"
                            x-cloak
                            type="button"
                            class="btn-secondary"
                            :disabled="!storageReady || exporting"
                            @click="exportQueuedSales()"
                            aria-describedby="offline-export-help"
                            x-text="exporting ? 'Exporting…' : 'Backup saved data (JSON)'"
                        ></button>
                        <button
                            x-show="online && canSyncHead"
                            x-cloak
                            type="button"
                            class="btn-primary"
                            :disabled="syncing"
                            @click="syncQueue()"
                            x-text="syncing ? 'Syncing…' : 'Sync pending sales'"
                        ></button>
                    </div>
                    <p id="offline-export-help" class="basis-full text-app-body-sm text-ink-muted">CSV lists all sales still saved in this browser, with estimated amounts and sync status. JSON keeps full saved details for support. Exporting does not sync or remove sales.</p>
                </footer>
            </section>
        </div>
    </div>
</x-layouts.app>

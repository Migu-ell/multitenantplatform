<x-layouts.app>
    <div
        x-data="quotationBuilder({
            products: {{ Illuminate\Support\Js::from($products->map(fn ($product) => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'price' => $product->price,
                'stock' => $product->stock,
                'tracks_stock' => $product->tracks_stock,
                'uom' => $product->uom,
            ])->values()) }},
            initialLines: {{ Illuminate\Support\Js::from(old('cart_items', [['id' => '', 'quantity' => 1]])) }},
            initialDiscountType: {{ Illuminate\Support\Js::from(old('discount_type', 'amount')) }},
        })"
        class="mx-auto max-w-4xl space-y-6"
    >
        <header>
            <h1 class="text-3xl font-bold text-gray-900">New quotation</h1>
            <p class="mt-2 text-gray-600">Save today's prices for the customer. Stock is checked now and again when you record the sale.</p>
        </header>

        @if ($errors->any())
            <div role="alert" class="rounded-lg bg-red-50 p-4 text-red-800">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <div class="workspace-panel overflow-visible p-5">
            <form method="POST" action="{{ route('app.quotations.store') }}" class="space-y-6" @submit="validateSelection($event)">
                @csrf
                <div class="space-y-4" @if($customers->isNotEmpty()) x-data="{ customerId: @js((string) old('customer_id', '')) }" @endif>
                    <label class="block">Customer name
                        <input type="text" name="customer_name" maxlength="255" value="{{ old('customer_name') }}" placeholder="Enter customer name" class="mt-1 block w-full rounded-lg border-gray-300" @if($customers->isNotEmpty()) :required="!customerId" @else required @endif>
                        <span class="text-sm text-gray-600">@if($customers->isNotEmpty()) Required for walk-ins. If blank for a saved customer, their saved name appears on the quotation and sale. @else Required. This name appears on the quotation and sale. @endif</span>
                    </label>
                    @if($customers->isNotEmpty())
                        <label class="block">Saved customer (optional)
                            <select name="customer_id" x-model="customerId" class="mt-1 block w-full rounded-lg border-gray-300">
                                <option value="">No saved customer</option>
                                @foreach ($customers as $customer)
                                    <option value="{{ $customer->id }}" @selected(old('customer_id') == $customer->id)>{{ $customer->name }}</option>
                                @endforeach
                            </select>
                            <span class="text-sm text-gray-600">Choose a saved customer to link this quotation to their record.</span>
                        </label>
                    @endif
                </div>

                <div class="space-y-3" aria-label="Quotation items">
                    <template x-for="(line, index) in lines" :key="line.key">
                        <div class="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-[minmax(0,1fr)_7rem_auto]">
                            <div class="relative min-w-0" @click.outside="close(line)">
                                <label :for="`quotation-product-${line.key}`" class="block text-sm font-medium text-slate-800">Product or service</label>
                                <input
                                    :id="`quotation-product-${line.key}`"
                                    x-model="line.query"
                                    type="search"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    :aria-controls="`quotation-options-${line.key}`"
                                    :aria-expanded="line.open.toString()"
                                    :aria-activedescendant="line.open && line.active >= 0 ? `quotation-option-${line.key}-${line.active}` : null"
                                    :aria-invalid="line.error ? 'true' : 'false'"
                                    :aria-describedby="line.error ? `quotation-error-${line.key}` : null"
                                    @focus="open(line)"
                                    @input="search(line)"
                                    @keydown.arrow-down.prevent="move(line, 1)"
                                    @keydown.arrow-up.prevent="move(line, -1)"
                                    @keydown.enter.prevent="chooseActive(line)"
                                    @keydown.escape.prevent="close(line)"
                                    @keydown.tab="close(line)"
                                    placeholder="Type a name or SKU"
                                    autocomplete="off"
                                    class="mt-1 block w-full rounded-lg border-slate-300 text-slate-900 placeholder:text-slate-500 focus:border-teal-600 focus:ring-teal-600"
                                >
                                <input type="hidden" :name="`cart_items[${index}][id]`" :value="line.id">
                                <p x-show="line.error" x-cloak :id="`quotation-error-${line.key}`" class="mt-1 text-sm text-red-700" x-text="line.error"></p>
                                <div
                                    x-show="line.open"
                                    x-cloak
                                    :id="`quotation-options-${line.key}`"
                                    role="listbox"
                                    class="absolute inset-x-0 top-full z-30 mt-1 max-h-64 overflow-y-auto rounded-lg border border-slate-300 bg-white shadow-lg"
                                >
                                    <template x-for="(product, optionIndex) in matches(line)" :key="product.id">
                                        <button
                                            type="button"
                                            role="option"
                                            tabindex="-1"
                                            :id="`quotation-option-${line.key}-${optionIndex}`"
                                            :aria-selected="(line.active === optionIndex).toString()"
                                            :aria-disabled="unavailable(product).toString()"
                                            :disabled="unavailable(product)"
                                            @mousedown.prevent
                                            @mouseenter="if (!unavailable(product)) line.active = optionIndex"
                                            @click="select(line, product)"
                                            class="flex w-full items-start justify-between gap-3 px-3 py-2 text-left text-sm text-teal-950 hover:bg-teal-50 focus:bg-teal-50 focus:outline-none disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-slate-500"
                                            :class="line.active === optionIndex ? 'bg-teal-50' : ''"
                                        >
                                            <span class="min-w-0"><span class="block font-semibold" x-text="product.name"></span><span class="block text-xs text-teal-800" x-text="product.sku || 'No SKU'"></span></span>
                                            <span class="shrink-0 text-right"><span class="block font-medium" x-text="priceLabel(product)"></span><span class="block text-xs text-teal-800" x-text="stockLabel(product)"></span></span>
                                        </button>
                                    </template>
                                    <p x-show="matches(line).length === 0" class="px-3 py-4 text-sm text-slate-600">No matching products or services. Try another name or SKU.</p>
                                </div>
                            </div>
                            <label class="block text-sm font-medium text-slate-800">Quantity
                                <input type="number" min="1" max="100000" :name="`cart_items[${index}][quantity]`" x-model="line.quantity" required class="mt-1 block w-full rounded-lg border-gray-300">
                            </label>
                            <button type="button" @click="remove(index)" :disabled="lines.length === 1" class="self-end rounded-lg px-2 py-2 text-sm font-semibold text-red-700 underline hover:bg-red-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-red-700 disabled:cursor-not-allowed disabled:opacity-40" :aria-label="`Remove item ${index + 1}`">Remove</button>
                        </div>
                    </template>
                </div>
                <button type="button" @click="add()" :disabled="lines.length >= 100" class="inline-flex min-h-11 items-center text-green-700 underline disabled:opacity-40">Add another item</button>

                <div class="grid gap-6 border-t border-slate-200 pt-6 sm:grid-cols-2">
                    <fieldset class="min-w-0 space-y-3">
                        <legend class="font-semibold text-slate-900">Discount <span class="font-normal text-slate-600">(optional)</span></legend>
                        <p class="text-sm text-slate-600">Reduces the item subtotal. Leave the amount blank for no discount.</p>
                        <label class="block text-sm font-medium">Discount type
                            <select name="discount_type" x-model="discountType" class="mt-1 block min-h-11 w-full rounded-lg border-gray-300">
                                <option value="amount" @selected(old('discount_type', 'amount') === 'amount')>Fixed amount (₱)</option>
                                <option value="percent" @selected(old('discount_type') === 'percent')>Percentage (%)</option>
                            </select>
                        </label>
                        <label class="block text-sm font-medium"><span x-text="discountType === 'percent' ? 'Discount rate (%)' : 'Discount amount (₱)'">Discount amount (₱)</span>
                            <input type="number" step="0.01" min="0" name="discount" value="{{ old('discount') }}" placeholder="0" class="mt-1 block min-h-11 w-full rounded-lg border-gray-300">
                        </label>
                    </fieldset>
                    <fieldset class="min-w-0 space-y-3">
                        <legend class="font-semibold text-slate-900">Labor charge <span class="font-normal text-slate-600">(optional)</span></legend>
                        <p class="text-sm text-slate-600">Charge for work such as installation or repair. Leave blank if no labor is charged or labor is already listed as an item.</p>
                        <label class="block text-sm font-medium">Labor amount (₱)
                            <input type="number" step="0.01" min="0" name="labor" value="{{ old('labor') }}" placeholder="0" class="mt-1 block min-h-11 w-full rounded-lg border-gray-300">
                        </label>
                        <p class="text-sm text-slate-600">Saving a quotation does not record payment.</p>
                    </fieldset>
                </div>
                <label class="block sm:max-w-sm">Valid until (optional)<input type="date" name="valid_until" value="{{ old('valid_until') }}" class="mt-1 block min-h-11 w-full rounded-lg border-gray-300"></label>
                <label class="block">Notes (optional)<textarea name="notes" maxlength="2000" class="mt-1 block w-full rounded-lg border-gray-300">{{ old('notes') }}</textarea></label>
                <div class="flex items-center gap-4"><x-button type="submit">Save quotation</x-button><a href="{{ route('app.quotations.index') }}" class="text-gray-600 underline">Cancel</a></div>
            </form>
        </div>
    </div>
</x-layouts.app>

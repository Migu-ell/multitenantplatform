<x-layouts.app>
    <div class="mx-auto max-w-4xl space-y-6">
        <header>
            <a href="{{ route('app.products.index') }}" class="text-sm font-semibold text-teal-700 underline">Back to products</a>
            <h1 class="mt-4 break-words text-2xl font-semibold text-slate-950">{{ $product->name }}</h1>
            <p class="mt-1 break-words text-sm text-slate-600">SKU: {{ $product->sku ?: 'Not assigned' }} · {{ $product->tracks_stock ? 'Current stock: '.$product->stock : 'Service — stock not tracked' }}</p>
        </header>
        @if ($product->is_draft)
            <p class="text-sm font-medium text-amber-800">Draft awaiting shop administrator activation.</p>
        @endif
        @if (session('success'))
            <p role="status" class="text-sm font-medium text-emerald-800">{{ session('success') }}</p>
        @endif
        <x-form-errors />
        @can('update', $product)
            <x-card>
                <h2 class="text-lg font-semibold">Product details</h2>
                <form action="{{ route('app.products.update', $product) }}" method="POST" class="mt-4 space-y-4">
                    @csrf
                    @method('PUT')
                    <x-input label="Product name" name="name" :value="$product->name" required />
                    <x-input label="Category" name="category_name" :value="$product->category?->name ?? ''" list="clerk-categories" maxlength="255" />
                    <datalist id="clerk-categories">
                        @foreach ($categories as $category)
                            <option value="{{ $category->name }}"></option>
                        @endforeach
                    </datalist>
                    <x-input label="Low stock alert at" name="low_stock_threshold" type="number" min="0" :value="$product->low_stock_threshold" required />
                    @can('managePricing', $product)
                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-input label="Selling price (₱)" name="price" type="number" min="0" step="0.01" :value="$product->price" required />
                            <x-input label="Cost (₱)" name="cost" type="number" min="0" step="0.01" :value="$product->cost" />
                        </div>
                        @if ($product->alt_uom)
                            <x-input :label="'Price per '.$product->alt_uom.' (₱)'" name="alt_price" type="number" min="0" step="0.01" :value="$product->alt_price" />
                        @endif
                    @endcan
                    <x-button type="submit" variant="primary">Save product details</x-button>
                </form>
            </x-card>
        @endcan
        @if ($product->tracks_stock && auth()->user()->can('restock', $product))
            <x-card>
                <h2 class="text-lg font-semibold">Receive stock</h2>
                <p class="mt-2 text-sm text-slate-600">Record the quantity received and a reason or delivery reference.</p>
                <form action="{{ route('app.products.stock', $product) }}" method="POST" class="mt-4 space-y-4" data-confirm-title="Receive stock?" data-confirm-message="Check the quantity and reference before saving.">
                    @csrf
                    <input type="hidden" name="movement_type" value="restock">
                    <input type="hidden" name="expected_stock" value="{{ $product->stock }}">
                    <x-input label="Units received" name="quantity" type="number" min="1" step="1" required />
                    @include('app.products.deliveries.dates')
                    <x-input label="Reason or delivery reference" name="reason" maxlength="1000" required />
                    <x-button type="submit" variant="primary">Receive stock</x-button>
                </form>
            </x-card>
        @endif
        @if ($product->tracks_stock)
            <x-card>
                <h2 class="text-lg font-semibold">Recent stock changes</h2>
                <div class="mt-4 overflow-x-auto" tabindex="0" role="region" aria-label="Stock movement history">
                    <table class="table-soft w-full min-w-[40rem]">
                        <thead>
                            <tr><th scope="col">When (Manila)</th><th scope="col">By</th><th scope="col">Movement</th><th scope="col">Count</th><th scope="col">Reason</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($stockLogs as $log)
                                <tr>
                                    <td class="whitespace-nowrap">{{ $log->created_at->timezone('Asia/Manila')->format('M d, Y H:i') }}</td>
                                    <td>{{ $log->actionBy?->name ?? 'Former user' }}</td>
                                    <td>{{ str_replace('_', ' ', $log->action_type) }}</td>
                                    <td class="whitespace-nowrap">{{ $log->old_stock }} → {{ $log->new_stock }}</td>
                                    <td>{{ $log->note }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5">No stock movements recorded yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-card>
        @endif
        @include('app.products.deliveries.balances')
    </div>
</x-layouts.app>

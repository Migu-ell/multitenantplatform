<x-layouts.app>
    <div class="h-[calc(100vh-8rem)] flex" x-data="posSystem()">
        <!-- Product Search Panel -->
        <div class="mr-4 flex w-2/3 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <!-- Search Bar -->
            <div class="p-4 border-b border-slate-200">
                <div class="relative">
                    <input type="text" 
                           x-model="searchQuery"
                           placeholder="Search products by name or SKU..."
                           class="form-control w-full px-4">
                    <i class="fas fa-search absolute right-3 top-3 text-slate-400"></i>
                </div>
            </div>
            
            <!-- Products Grid -->
            <div class="flex-1 overflow-auto p-4">
                <div class="grid grid-cols-2 gap-4">
                    <template x-for="product in filteredProducts" :key="product.id">
                        <div class="cursor-pointer rounded-2xl border border-slate-200 bg-white p-4 transition hover:border-green-400 hover:shadow-sm"
                             @click="addToCart(product)">
                            <div class="mb-2 flex h-20 items-center justify-center rounded-xl bg-slate-100">
                                <i class="fas fa-box text-2xl text-slate-400"></i>
                            </div>
                            <h4 class="font-semibold text-slate-950 text-sm truncate" x-text="product.name"></h4>
                            <p class="text-xs text-slate-500 mb-2" x-text="'SKU: ' + product.sku"></p>
                            <div class="flex justify-between items-center">
                                <p class="font-bold text-green-600" x-text="'₱' + product.price.toFixed(2)"></p>
                                <p class="text-xs text-slate-500" x-text="product.stock + ' in stock'"></p>
                            </div>
                        </div>
                    </template>
                </div>
                
                <div x-show="filteredProducts.length === 0" class="text-center py-12 text-slate-500">
                    <i class="fas fa-search text-3xl mb-2 block"></i>
                    <p>No products found</p>
                </div>
            </div>
        </div>
        
        <!-- Cart Panel -->
        <div class="flex w-1/3 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <!-- Cart Header -->
            <div class="border-b border-green-100 bg-green-50 p-4">
                <h2 class="font-bold text-slate-950">Shopping Cart</h2>
                <p class="text-sm text-slate-500" x-text="cart.length + ' item(s)'"></p>
            </div>
            
            <!-- Cart Items -->
            <div class="flex-1 overflow-auto p-4 space-y-2">
                <template x-for="(item, index) in cart" :key="index">
                    <div class="rounded-2xl border border-slate-200 bg-slate-50 p-3">
                        <div class="flex justify-between mb-2">
                            <p class="font-medium text-sm text-slate-950" x-text="item.name"></p>
                            <button @click="removeFromCart(index)" class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-red-600 transition hover:bg-red-50 hover:text-red-800">
                                <i class="fas fa-trash text-xs"></i>
                            </button>
                        </div>
                        <div class="flex items-center justify-between text-sm">
                            <div class="flex items-center gap-2">
                                <button @click="decrementQty(index)" class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-white text-slate-700 ring-1 ring-slate-200 transition hover:bg-slate-50">-</button>
                                <input type="number" x-model.number="item.quantity" @change="updateCartTotals()"
                                       class="form-control w-10 py-1 text-center">
                                <button @click="incrementQty(index)" class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-white text-slate-700 ring-1 ring-slate-200 transition hover:bg-slate-50">+</button>
                            </div>
                            <p class="font-semibold text-slate-950" x-text="'₱' + (item.price * item.quantity).toFixed(2)"></p>
                        </div>
                    </div>
                </template>
                
                <div x-show="cart.length === 0" class="text-center py-12 text-slate-500">
                    <i class="fas fa-shopping-cart text-3xl mb-2 block"></i>
                    <p>Cart is empty</p>
                </div>
            </div>
            
            <!-- Cart Totals & Payment -->
            <div class="p-4 border-t border-slate-200 space-y-3 bg-slate-50">
                <!-- Totals -->
                <div class="space-y-2 text-sm">
                    <div class="flex justify-between">
                        <span class="text-slate-500">Subtotal:</span>
                        <span class="font-semibold text-slate-950" x-text="'₱' + subtotal.toFixed(2)"></span>
                    </div>
                    
                    <div class="flex items-center gap-2">
                        <span class="text-slate-500">Discount:</span>
                        <input type="number" x-model.number="discount" @change="updateCartTotals()"
                               class="form-control w-24 py-1">
                        <span class="text-sm text-slate-500">₱</span>
                    </div>
                    
                    <div class="flex justify-between">
                        <span class="text-slate-500">Tax (12%):</span>
                        <span class="font-semibold text-slate-950" x-text="'₱' + tax.toFixed(2)"></span>
                    </div>
                    
                    <div class="flex justify-between text-base pt-2 border-t border-slate-300">
                        <span class="font-bold text-slate-950">Total:</span>
                        <span class="font-bold text-green-600 text-lg" x-text="'₱' + total.toFixed(2)"></span>
                    </div>
                </div>
                
                <!-- Payment Method -->
                <x-select name="payment_method" x-model="paymentMethod" @change="updateCartTotals()"
                          :options="['cash' => 'Cash', 'gcash' => 'GCash', 'card' => 'Card']" 
                />
                
                <!-- Change Calculation (for cash only) -->
                <div x-show="paymentMethod === 'cash'" class="space-y-2">
                    <input type="number" x-model.number="amountPaid" @change="updateCartTotals()"
                           placeholder="Amount paid" class="form-control w-full">
                    <div x-show="amountPaid > 0" class="rounded-xl bg-green-50 p-2 text-sm text-green-800">
                        <p class="text-slate-500">Change:</p>
                        <p class="font-bold text-green-600 text-lg" x-text="'₱' + change.toFixed(2)"></p>
                    </div>
                </div>
                
                <!-- Action Buttons -->
                <div class="flex gap-2 pt-2">
                    <button @click="clearCart()" class="flex-1 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-50">
                        Clear
                    </button>
                    <button @click="completeSale()" :disabled="cart.length === 0" 
                            class="flex-1 rounded-xl bg-green-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-green-700 disabled:cursor-not-allowed disabled:opacity-50">
                        Complete Sale
                    </button>
                </div>
            </div>
        </div>
    </div>
    
    <script>
        function posSystem() {
            return {
                products: @json($products ?? []),
                searchQuery: '',
                cart: [],
                subtotal: 0,
                tax: 0,
                discount: 0,
                total: 0,
                paymentMethod: 'cash',
                amountPaid: 0,
                change: 0,
                
                get filteredProducts() {
                    if (!this.searchQuery) return this.products;
                    return this.products.filter(p => 
                        p.name.toLowerCase().includes(this.searchQuery.toLowerCase()) ||
                        p.sku.toLowerCase().includes(this.searchQuery.toLowerCase())
                    );
                },
                
                addToCart(product) {
                    if (product.stock <= 0) {
                        alert('Out of stock');
                        return;
                    }
                    
                    const existing = this.cart.find(item => item.id === product.id);
                    if (existing) {
                        existing.quantity++;
                    } else {
                        this.cart.push({...product, quantity: 1});
                    }
                    this.updateCartTotals();
                },
                
                removeFromCart(index) {
                    this.cart.splice(index, 1);
                    this.updateCartTotals();
                },
                
                incrementQty(index) {
                    this.cart[index].quantity++;
                    this.updateCartTotals();
                },
                
                decrementQty(index) {
                    if (this.cart[index].quantity > 1) {
                        this.cart[index].quantity--;
                        this.updateCartTotals();
                    }
                },
                
                updateCartTotals() {
                    this.subtotal = this.cart.reduce((sum, item) => sum + (item.price * item.quantity), 0);
                    this.tax = (this.subtotal - this.discount) * 0.12;
                    this.total = this.subtotal - this.discount + this.tax;
                    this.change = Math.max(0, this.amountPaid - this.total);
                },
                
                clearCart() {
                    if (confirm('Clear cart?')) {
                        this.cart = [];
                        this.updateCartTotals();
                        this.amountPaid = 0;
                    }
                },
                
                completeSale() {
                    if (this.paymentMethod === 'cash' && this.amountPaid < this.total) {
                        alert('Insufficient payment');
                        return;
                    }
                    
                    // Create sale form and submit
                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.action = '{{ route("app.sales.store") }}';
                    
                    form.innerHTML = `
                        @csrf
                        <input type="hidden" name="discount" value="${this.discount}">
                        <input type="hidden" name="payment_method" value="${this.paymentMethod}">
                        <input type="hidden" name="amount_paid" value="${this.amountPaid}">
                        <input type="hidden" name="cart_items" value="${JSON.stringify(this.cart)}">
                    `;
                    
                    document.body.appendChild(form);
                    form.submit();
                }
            }
        }
    </script>
</x-layouts.app>
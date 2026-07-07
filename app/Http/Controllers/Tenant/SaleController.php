<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaleController extends Controller
{
    public function index()
    {
        $salesQuery = Sale::with(['customer', 'items'])
            ->where('tenant_id', tenant('id'));

        if (auth()->user()->role === 'cashier') {
            $salesQuery->where('cashier_id', auth()->id());
        }

        $sales = $salesQuery->latest()->paginate(15);

        return view('app.sales.index', compact('sales'));
    }

    public function create()
    {
        $products = Product::where('tenant_id', tenant('id'))
            ->where('is_active', true)
            ->with('category')
            ->get(['id', 'sku', 'name', 'price', 'stock', 'uom', 'category_id'])
            ->map(function ($product) {
                return [
                    'id' => $product->id,
                    'sku' => $product->sku,
                    'name' => $product->name,
                    'price' => (float) $product->price,
                    'stock' => (int) $product->stock,
                    'uom' => $product->uom,
                    'category_name' => $product->category?->name ?? 'Uncategorized',
                ];
            });

        $categories = $products->pluck('category_name')->unique()->filter()->values();

        $recentTransactions = Sale::where('tenant_id', tenant('id'))
            ->with(['cashier'])
            ->latest()
            ->limit(5)
            ->get();

        $lowStockProducts = Product::where('tenant_id', tenant('id'))
            ->whereColumn('stock', '<=', 'low_stock_threshold')
            ->orderBy('stock', 'asc')
            ->limit(5)
            ->get();

        return view('app.sales.create', compact('products', 'categories', 'recentTransactions', 'lowStockProducts'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'payment_method' => 'required|in:cash,gcash,card',
            'amount_paid' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'cart_items' => 'required|string',
        ]);

        $cartItems = json_decode($validated['cart_items'], true);

        if (!is_array($cartItems) || count($cartItems) === 0) {
            return back()->withErrors(['cart_items' => 'Cart is empty.']);
        }

        DB::beginTransaction();

        try {
            $subtotal = 0;
            $itemsPayload = [];

            foreach ($cartItems as $item) {
                $productId = $item['id'] ?? null;
                $quantity = (int) ($item['quantity'] ?? 0);

                if (!$productId || $quantity <= 0) {
                    continue;
                }

                $product = Product::where('tenant_id', tenant('id'))
                    ->findOrFail($productId);

                if ($product->stock < $quantity) {
                    DB::rollBack();
                    return back()->withErrors(['cart_items' => "Insufficient stock for {$product->name}."]);
                }

                $lineTotal = $product->price * $quantity;
                $subtotal += $lineTotal;

                $itemsPayload[] = [
                    'product' => $product,
                    'quantity' => $quantity,
                    'line_total' => $lineTotal,
                ];
            }

            $discount = (float) ($validated['discount'] ?? 0);
            $discount = min($discount, $subtotal);
            $taxBase = max(0, $subtotal - $discount);
            $vatAmount = $taxBase * 0.12;
            $totalAmount = $taxBase + $vatAmount;
            $amountPaid = (float) ($validated['amount_paid'] ?? 0);
            $changeAmount = max(0, $amountPaid - $totalAmount);

            $sale = Sale::create([
                'tenant_id' => tenant('id'),
                'cashier_id' => auth()->id(),
                'customer_id' => null,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'vat_amount' => $vatAmount,
                'total_amount' => $totalAmount,
                'amount_paid' => $amountPaid,
                'change_amount' => $changeAmount,
                'payment_method' => $validated['payment_method'],
            ]);

            foreach ($itemsPayload as $payload) {
                $product = $payload['product'];
                $quantity = $payload['quantity'];
                $lineTotal = $payload['line_total'];

                SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'uom' => $product->uom,
                    'quantity' => $quantity,
                    'unit_price' => $product->price,
                    'line_total' => $lineTotal,
                ]);

                $product->decrement('stock', $quantity);
            }

            DB::commit();

            return redirect()->route('app.sales.index')
                ->with('success', 'Sale recorded successfully.');
        } catch (\Throwable $e) {
            DB::rollBack();
            return back()->withErrors(['cart_items' => 'Sale failed: ' . $e->getMessage()]);
        }
    }

    public function show(string $id)
    {
        abort(404);
    }

    public function edit(string $id)
    {
        abort(404);
    }

    public function update(Request $request, string $id)
    {
        abort(404);
    }

    public function destroy(string $id)
    {
        abort(404);
    }
}

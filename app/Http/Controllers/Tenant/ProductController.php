<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockLog;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function index()
    {
        $products = Product::with('category')
            ->where('tenant_id', tenant('id'))
            ->latest()
            ->paginate(15);

        return view('tenant.products.index', compact('products'));
    }

    public function create()
    {
        $categories = Category::where('tenant_id', tenant('id'))->get();
        return view('tenant.products.create', compact('categories'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'               => 'required|string|max:100',
            'category_id'        => 'nullable|exists:categories,id',
            'sku'                => 'nullable|string|max:100',
            'price'              => 'required|numeric|min:0',
            'cost'               => 'nullable|numeric|min:0',
            'stock'              => 'required|integer|min:0',
            'low_stock_threshold'=> 'required|integer|min:0',
            'uom'                => 'nullable|string|max:50',
            'alt_uom'            => 'nullable|string|max:50',
            'alt_factor'         => 'nullable|numeric|min:0',
            'alt_price'          => 'nullable|numeric|min:0',
        ]);

        $validated['tenant_id'] = tenant('id');

        $product = Product::create($validated);

        // Log initial stock
        if ($product->stock > 0) {
            StockLog::create([
                'tenant_id'   => tenant('id'),
                'product_id'  => $product->id,
                'action_by'   => auth()->id(),
                'old_stock'   => 0,
                'new_stock'   => $product->stock,
                'qty_changed' => $product->stock,
                'action_type' => 'initial_stock',
                'note'        => 'Initial stock on product creation',
            ]);
        }

        return redirect()->route('products.index')
            ->with('success', 'Product created successfully.');
    }

    public function show(Product $product)
    {
        $logs = StockLog::where('product_id', $product->id)
            ->latest()->take(20)->get();
        return view('tenant.products.show', compact('product', 'logs'));
    }

    public function edit(Product $product)
    {
        $categories = Category::where('tenant_id', tenant('id'))->get();
        return view('tenant.products.edit', compact('product', 'categories'));
    }

    public function update(Request $request, Product $product)
    {
        $validated = $request->validate([
            'name'               => 'required|string|max:100',
            'category_id'        => 'nullable|exists:categories,id',
            'sku'                => 'nullable|string|max:100',
            'price'              => 'required|numeric|min:0',
            'cost'               => 'nullable|numeric|min:0',
            'low_stock_threshold'=> 'required|integer|min:0',
            'uom'                => 'nullable|string|max:50',
            'alt_uom'            => 'nullable|string|max:50',
            'alt_factor'         => 'nullable|numeric|min:0',
            'alt_price'          => 'nullable|numeric|min:0',
        ]);

        $product->update($validated);

        return redirect()->route('products.index')
            ->with('success', 'Product updated successfully.');
    }

    public function destroy(Product $product)
    {
        $product->delete();
        return redirect()->route('products.index')
            ->with('success', 'Product deleted.');
    }
}
<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreProductRequest;
use App\Http\Requests\Tenant\UpdateProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ProductController extends Controller
{
    public function index()
    {
        Gate::authorize('viewAny', Product::class);

        $products = Product::with('category')
            ->latest()
            ->paginate(15);

        return view('app.products.index', compact('products'));
    }

    public function create()
    {
        Gate::authorize('create', Product::class);
        $categories = Category::orderBy('name')->get();

        return view('app.products.create', compact('categories'));
    }

    public function store(StoreProductRequest $request)
    {
        DB::connection('tenant')->transaction(function () use ($request): void {
            $product = Product::create($request->validated());

            if ($product->stock > 0) {
                StockLog::create([
                    'product_id' => $product->id,
                    'action_by' => $request->user()->id,
                    'old_stock' => 0,
                    'new_stock' => $product->stock,
                    'qty_changed' => $product->stock,
                    'action_type' => 'initial_stock',
                    'note' => 'Initial stock on product creation',
                ]);
            }
        });

        return redirect()->route('app.products.index')
            ->with('success', 'Product created successfully.');
    }

    public function show(Product $product)
    {
        abort(404);
    }

    public function edit(Product $product)
    {
        Gate::authorize('update', $product);
        $categories = Category::orderBy('name')->get();

        return view('app.products.edit', compact('product', 'categories'));
    }

    public function update(UpdateProductRequest $request, Product $product)
    {
        $product->update($request->validated());

        return redirect()->route('app.products.index')
            ->with('success', 'Product updated successfully.');
    }

    public function destroy(Product $product)
    {
        Gate::authorize('delete', $product);
        $product->update(['is_active' => false]);

        return redirect()->route('app.products.index')
            ->with('success', 'Product archived.');
    }
}

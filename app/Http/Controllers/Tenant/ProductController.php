<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreProductRequest;
use App\Http\Requests\Tenant\UpdateProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', Product::class);

        $perPage = $request->query('per_page');
        $perPage = in_array($perPage, ['10', '15', '25', '50'], true) ? (int) $perPage : 10;
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $search = trim((string) $request->query('q', ''));

        $products = Product::with('category')
            ->when($search !== '', function ($query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(function ($matches) use ($term): void {
                    $matches->where('sku', 'like', $term)
                        ->orWhere('name', 'like', $term)
                        ->orWhereHas('category', fn ($category) => $category->where('name', 'like', $term));
                });
            })
            ->latest()
            ->paginate($perPage)
            ->withQueryString();
        $lowStockCount = Product::where('is_active', true)
            ->whereColumn('stock', '<=', 'low_stock_threshold')
            ->count();

        return view('app.products.index', compact('products', 'lowStockCount', 'search'));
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

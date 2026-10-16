<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Actions\Inventory\MoveProductStockAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\MoveProductStockRequest;
use App\Http\Requests\Tenant\StoreProductRequest;
use App\Http\Requests\Tenant\UpdateProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    public function index(Request $request, BuildTenantPageSummary $buildPageSummary)
    {
        Gate::authorize('viewAny', Product::class);

        $perPage = $request->query('per_page');
        $perPage = in_array($perPage, ['10', '15', '25', '50'], true) ? (int) $perPage : 10;
        $sortColumns = [
            'sku' => 'products.sku',
            'name' => 'products.name',
            'category' => 'sort_categories.name',
            'price' => 'products.price',
            'cost' => 'products.cost',
            'stock' => 'products.stock',
            'uom' => 'products.uom',
        ];
        $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'string', Rule::in([...array_keys($sortColumns), 'newest', 'oldest', 'name_asc', 'name_desc'])],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);
        $search = trim((string) $request->query('q', ''));
        $sort = $request->query('sort') ?: 'newest';
        $direction = $request->query('direction') ?: 'asc';

        $products = Product::with('category')
            ->select('products.*')
            ->when($sort === 'category', fn ($query) => $query->leftJoin('categories as sort_categories', 'sort_categories.id', '=', 'products.category_id'))
            ->when($search !== '', function ($query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(function ($matches) use ($term): void {
                    $matches->where('products.sku', 'like', $term)
                        ->orWhere('products.name', 'like', $term)
                        ->orWhereHas('category', fn ($category) => $category->where('name', 'like', $term));
                });
            })
            ->when(
                array_key_exists($sort, $sortColumns),
                fn ($query) => $query->orderBy($sortColumns[$sort], $direction)->orderBy('products.id'),
                function ($query) use ($sort): void {
                    if (in_array($sort, ['name_asc', 'name_desc'], true)) {
                        $query->orderBy('products.name', $sort === 'name_asc' ? 'asc' : 'desc')->orderBy('products.id');
                    } else {
                        $query->orderBy('products.created_at', $sort === 'oldest' ? 'asc' : 'desc')->orderBy('products.id', $sort === 'oldest' ? 'asc' : 'desc');
                    }
                },
            )
            ->paginate($perPage)
            ->withQueryString();
        $lowStockCount = Product::where('is_active', true)
            ->where('tracks_stock', true)
            ->whereColumn('stock', '<=', 'low_stock_threshold')
            ->count();

        $pageSummary = $buildPageSummary->forPage('products');

        return view('app.products.index', compact('products', 'lowStockCount', 'search', 'sort', 'direction', 'pageSummary'));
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

        $stockLogs = $product->stockLogs()->with('actionBy')->latest()->limit(20)->get();

        return view('app.products.edit', compact('product', 'categories', 'stockLogs'));
    }

    public function update(UpdateProductRequest $request, Product $product)
    {
        DB::connection('tenant')->transaction(function () use ($request, $product): void {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $data = $request->validated();
            if (array_key_exists('tracks_stock', $data) && (bool) $data['tracks_stock'] !== $locked->tracks_stock && (int) $locked->stock !== 0) {
                throw ValidationException::withMessages(['tracks_stock' => 'Record a stock correction to zero with a reason before changing stock tracking.']);
            }
            $locked->update($data);
        });

        return redirect()->route('app.products.index')
            ->with('success', 'Product updated successfully.');
    }

    public function moveStock(MoveProductStockRequest $request, Product $product, MoveProductStockAction $action)
    {
        $action->execute($product, $request->validated(), $request->user());

        return redirect()->route('app.products.edit', $product)->with('success', 'Stock movement recorded.');
    }

    public function destroy(Product $product)
    {
        Gate::authorize('delete', $product);
        DB::connection('tenant')->transaction(function () use ($product): void {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $locked->update(['is_active' => false]);
        });

        return redirect()->route('app.products.index')
            ->with('success', 'Product archived.');
    }
}

<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Actions\Inventory\BuildProductListQuery;
use App\Actions\Inventory\MoveProductStockAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\MoveProductStockRequest;
use App\Http\Requests\Tenant\ProductListRequest;
use App\Http\Requests\Tenant\StoreProductRequest;
use App\Http\Requests\Tenant\UpdateProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    public function index(ProductListRequest $request, BuildTenantPageSummary $buildPageSummary, BuildProductListQuery $productList)
    {
        Gate::authorize('viewAny', Product::class);

        $perPage = $request->query('per_page');
        $perPage = in_array($perPage, ['10', '15', '25', '50'], true) ? (int) $perPage : 10;
        $search = trim((string) $request->query('q', ''));
        $sort = $request->query('sort') ?: 'newest';
        $direction = $request->query('direction') ?: 'asc';

        $products = $productList->execute($request->validated())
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
            $data = $this->withCategory($request->validated());
            $data['cost'] = $data['cost'] ?? 0;
            $product = Product::create($data);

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
            $data = $this->withCategory($request->validated());
            if (($data['cost'] ?? null) === null) {
                unset($data['cost']);
            }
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

    private function withCategory(array $data): array
    {
        if (array_key_exists('category_name', $data)) {
            $name = $data['category_name'];
            $category = $name === null || $name === '' ? null : Category::query()
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                ->first();
            $data['category_id'] = $name === null || $name === '' ? null : ($category ?? Category::firstOrCreate(['name' => $name]))->id;
            unset($data['category_name']);
        }

        return $data;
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

<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Actions\Inventory\BuildProductListQuery;
use App\Actions\Inventory\DeliveryLedger;
use App\Actions\Inventory\MoveProductStockAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\MoveProductStockRequest;
use App\Http\Requests\Tenant\ProductListRequest;
use App\Http\Requests\Tenant\StoreProductRequest;
use App\Http\Requests\Tenant\UpdateProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockLog;
use App\Models\User;
use App\Support\Tenancy\StockReviewRules;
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
            ->where('is_draft', false)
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

    public function store(StoreProductRequest $request, DeliveryLedger $ledger)
    {
        $draft = DB::connection('tenant')->transaction(function () use ($request, $ledger): bool {
            $actor = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('create', Product::class);
            abort_unless($actor->role === $request->user()->role
                && $actor->permitsProductPricing() === $request->user()->permitsProductPricing(), 403);
            $dates = $request->safe()->only(['received_on', 'expires_on', 'lot_code']);
            $data = $this->withCategory($request->safe()->except(['received_on', 'expires_on', 'lot_code']));
            $data['cost'] = $data['cost'] ?? 0;
            $draft = ! $actor->permitsProductPricing();
            $data['price'] = $draft ? 0 : $data['price'];
            $product = new Product($data);
            $product->forceFill(['is_draft' => $draft, 'is_active' => ! $draft])->save();

            if ($product->stock > 0) {
                $log = StockLog::create([
                    'product_id' => $product->id,
                    'action_by' => $request->user()->id,
                    'old_stock' => 0,
                    'new_stock' => $product->stock,
                    'qty_changed' => $product->stock,
                    'action_type' => 'initial_stock',
                    'note' => 'Initial stock on product creation',
                ]);
                $ledger->receive($product, $log, $dates, 'opening');
            }

            return $draft;
        });

        return redirect()->route('app.products.index')
            ->with('success', $draft
                ? 'Draft saved. The shop administrator can review its price and activate it.'
                : 'Product created and available for sale.');
    }

    public function show(Product $product)
    {
        abort(404);
    }

    public function edit(Product $product)
    {
        Gate::authorize('view', $product);
        $categories = Category::orderBy('name')->get();

        $stockLogs = $product->stockLogs()->with('actionBy')->latest()->limit(20)->get();

        $deliveries = $product->stockDeliveries()->where('remaining_quantity', '>', 0)->orderBy('id')->get();
        $reviewRules = StockReviewRules::current();

        return view(auth()->user()->role === 'inventory_clerk' ? 'app.products.clerk-edit' : 'app.products.edit',
            compact('product', 'categories', 'stockLogs', 'deliveries', 'reviewRules'));
    }

    public function update(UpdateProductRequest $request, Product $product)
    {
        DB::connection('tenant')->transaction(function () use ($request, $product): void {
            $actor = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->role === $request->user()->role
                && $actor->permitsProductPricing() === $request->user()->permitsProductPricing(), 403);
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $locked);
            $data = $request->validated();
            $activate = $request->boolean('activate');
            if (array_key_exists('expected_review', $data)) {
                if (! $locked->is_draft || ! hash_equals($locked->draftReviewToken(), (string) $data['expected_review'])) {
                    throw ValidationException::withMessages(['activate' => 'This draft changed while you were reviewing it. Reload and review the latest details before saving or activating.']);
                }
            }
            if ($activate) {
                Gate::forUser($actor)->authorize('activate', $locked);
            }
            unset($data['activate'], $data['expected_review']);
            $data = $this->withCategory($data);
            if (($data['cost'] ?? null) === null) {
                unset($data['cost']);
            }
            if (array_key_exists('tracks_stock', $data) && (bool) $data['tracks_stock'] !== $locked->tracks_stock && (int) $locked->stock !== 0) {
                throw ValidationException::withMessages(['tracks_stock' => 'Record a stock correction to zero with a reason before changing stock tracking.']);
            }
            $physical = (bool) ($data['tracks_stock'] ?? $locked->tracks_stock);
            if (! $physical && ! empty($data['tracks_expiry'])) {
                throw ValidationException::withMessages(['tracks_expiry' => 'Expiry tracking applies only to physical stock.']);
            }
            if (! $physical) {
                $data['tracks_expiry'] = false;
            }
            if ($locked->tracks_expiry && array_key_exists('tracks_expiry', $data) && ! $data['tracks_expiry']
                && $locked->stockDeliveries()->where('remaining_quantity', '>', 0)->whereNotNull('expires_on')->exists()) {
                throw ValidationException::withMessages(['tracks_expiry' => 'This product has remaining deliveries with labelled expiry dates. Keep tracking their expiry.']);
            }
            $locked->update($data);
            if ($activate) {
                $locked->forceFill(['is_draft' => false, 'is_active' => true])->save();
            }
        });

        return redirect()->route('app.products.index')
            ->with('success', $request->boolean('activate') ? 'Product activated and available for sale.' : 'Product updated successfully.');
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
            $locked->forceFill(['is_active' => false, 'is_draft' => false])->save();
        });

        return redirect()->route('app.products.index')
            ->with('success', 'Product archived.');
    }
}

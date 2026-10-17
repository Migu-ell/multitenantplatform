<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Actions\Sales\BuildOfflineOwnerKeyAction;
use App\Actions\Sales\RecordSaleAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreSaleRequest;
use App\Models\Product;
use App\Models\RmaClaim;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Support\Sales\ProductSaleIdentity;
use App\Support\Sales\TenantSalesTax;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SaleController extends Controller
{
    public function index(Request $request, BuildTenantPageSummary $buildPageSummary)
    {
        Gate::authorize('viewAny', Sale::class);
        $salesQuery = Sale::with(['customer', 'items', 'historicalSale']);
        $request->validate(['sort' => ['nullable', 'in:newest,oldest,name_asc,name_desc'], 'q' => ['nullable', 'string', 'max:100']]);
        $sort = $request->query('sort', 'newest');
        $search = trim((string) $request->query('q', ''));
        $salesQuery->when($search !== '', fn ($query) => $query->where(function ($matches) use ($search): void {
            $matches->where('purchaser_name', 'like', '%'.$search.'%')
                ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', '%'.$search.'%'))
                ->orWhereHas('historicalSale', fn ($history) => $history
                    ->where('source_sale_id', 'like', '%'.$search.'%')
                    ->orWhere('financials->cashier_name', 'like', '%'.$search.'%'));
        }));

        if (auth()->user()->role === 'cashier') {
            $salesQuery->where('cashier_id', auth()->id());
        }

        $perPage = $request->query('per_page');
        $perPage = in_array($perPage, ['10', '15', '25', '50'], true) ? (int) $perPage : 10;

        $salesTotalAmount = (clone $salesQuery)->sum('total_amount');
        $salesRefundAmount = RmaClaim::where('status', 'refunded')
            ->whereIn('sale_item_id', SaleItem::select('id')->whereIn('sale_id', (clone $salesQuery)->select('sales.id')))
            ->sum('refund_amount');
        if (in_array($sort, ['name_asc', 'name_desc'], true)) {
            $direction = $sort === 'name_asc' ? 'ASC' : 'DESC';
            $salesQuery->orderByRaw(
                "COALESCE(sales.purchaser_name, (SELECT customers.name FROM customers WHERE customers.id = sales.customer_id), 'Walk-in') ".$direction
            )->latestOccurrence();
        } elseif ($sort === 'oldest') {
            $salesQuery->orderByRaw('COALESCE(sales.occurred_at, sales.created_at) ASC')->orderBy('sales.id');
        } else {
            $salesQuery->latestOccurrence();
        }
        $sales = $salesQuery->paginate($perPage)->withQueryString();

        $pageSummary = $buildPageSummary->forPage('sales', $request->user());

        return view('app.sales.index', compact('sales', 'salesTotalAmount', 'salesRefundAmount', 'sort', 'search', 'pageSummary'));
    }

    public function create(BuildOfflineOwnerKeyAction $buildOfflineOwnerKey, TenantSalesTax $tenantSalesTax)
    {
        Gate::authorize('create', Sale::class);
        $offlineOwnerKey = $buildOfflineOwnerKey->execute(tenant(), auth('web')->user());
        $taxBasisPoints = $tenantSalesTax->currentBasisPoints();
        $products = Product::where('is_active', true)
            ->with('category')
            ->get(['id', 'sku', 'name', 'price', 'stock', 'tracks_stock', 'warranty_days', 'uom', 'category_id'])
            ->map(function ($product) {
                return [
                    'id' => $product->id,
                    'sku' => $product->sku,
                    'name' => $product->name,
                    'price' => (float) $product->price,
                    'stock' => (int) $product->stock,
                    'tracks_stock' => $product->tracks_stock,
                    'warranty_days' => (int) $product->warranty_days,
                    'uom' => $product->uom,
                    'identity_version' => ProductSaleIdentity::version($product),
                    'category_name' => $product->category?->name ?? 'Uncategorized',
                ];
            });

        $categories = $products->pluck('category_name')->unique()->filter()->values();

        $recentTransactions = Sale::with(['cashier'])
            ->latestOccurrence()
            ->limit(5)
            ->get();

        $lowStockProducts = Product::where('tracks_stock', true)->where('is_active', true)->whereColumn('stock', '<=', 'low_stock_threshold')
            ->orderBy('stock', 'asc')
            ->limit(5)
            ->get();

        return view('app.sales.create', compact(
            'products',
            'categories',
            'recentTransactions',
            'lowStockProducts',
            'offlineOwnerKey',
            'taxBasisPoints',
        ));
    }

    public function store(StoreSaleRequest $request, RecordSaleAction $recordSale)
    {
        try {
            $sale = $recordSale->execute($request->validated(), $request->user());

            return redirect()->route('app.sales.index')
                ->with('success', 'Order '.$sale->order_reference.' recorded successfully.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->withErrors([
                'cart_items' => 'The sale could not be completed. Please try again.',
            ]);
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

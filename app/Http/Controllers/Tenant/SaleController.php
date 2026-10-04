<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Sales\BuildOfflineOwnerKeyAction;
use App\Actions\Sales\RecordSaleAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreSaleRequest;
use App\Models\Product;
use App\Models\Sale;
use App\Support\Sales\TenantSalesTax;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SaleController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', Sale::class);
        $salesQuery = Sale::with(['customer', 'items']);

        if (auth()->user()->role === 'cashier') {
            $salesQuery->where('cashier_id', auth()->id());
        }

        $perPage = $request->query('per_page');
        $perPage = in_array($perPage, ['10', '15', '25', '50'], true) ? (int) $perPage : 10;

        $salesTotalAmount = (clone $salesQuery)->sum('total_amount');
        $sales = $salesQuery->latestOccurrence()->paginate($perPage)->withQueryString();

        return view('app.sales.index', compact('sales', 'salesTotalAmount'));
    }

    public function create(BuildOfflineOwnerKeyAction $buildOfflineOwnerKey, TenantSalesTax $tenantSalesTax)
    {
        Gate::authorize('create', Sale::class);
        $offlineOwnerKey = $buildOfflineOwnerKey->execute(tenant(), auth('web')->user());
        $taxBasisPoints = $tenantSalesTax->currentBasisPoints();
        $products = Product::where('is_active', true)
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

        $recentTransactions = Sale::with(['cashier'])
            ->latestOccurrence()
            ->limit(5)
            ->get();

        $lowStockProducts = Product::whereColumn('stock', '<=', 'low_stock_threshold')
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
            $recordSale->execute($request->validated(), $request->user());

            return redirect()->route('app.sales.index')
                ->with('success', 'Sale recorded successfully.');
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

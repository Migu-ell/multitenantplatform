<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Inventory\BuildProductListQuery;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ProductListRequest;
use App\Models\Product;
use App\Support\CsvExport;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventoryExportController extends Controller
{
    public function __invoke(ProductListRequest $request, BuildProductListQuery $products): StreamedResponse
    {
        Gate::authorize('export', Product::class);
        $filters = $request->validated();
        $tenant = tenant();
        $generatedAt = now('Asia/Manila');

        return response()->streamDownload(function () use ($products, $filters, $tenant, $generatedAt): void {
            $tenant->run(function () use ($products, $filters, $generatedAt): void {
                $stream = fopen('php://output', 'w');
                fwrite($stream, "\xEF\xBB\xBF");
                CsvExport::writeRow($stream, ['SKU', 'Product name', 'Category', 'Base unit', 'Current quantity', 'Stock tracked', 'Low-stock threshold', 'Selling price', 'Status', 'Exported at (Asia/Manila)']);
                foreach ($products->execute($filters)->lazy(500) as $product) {
                    CsvExport::writeRow($stream, [
                        $product->sku, $product->name, $product->category?->name ?? 'Uncategorized', $product->uom,
                        $product->tracks_stock ? $product->stock : '', $product->tracks_stock ? 'Yes' : 'No',
                        $product->tracks_stock ? $product->low_stock_threshold : '', $product->is_draft ? '' : $product->price,
                        $product->is_draft ? 'Draft' : ($product->is_active ? 'Active' : 'Archived'), $generatedAt->format('Y-m-d H:i:s P'),
                    ]);
                }
                fclose($stream);
            });
        }, 'inventory-'.$generatedAt->format('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

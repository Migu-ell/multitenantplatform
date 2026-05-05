<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ImportController extends Controller
{
    private $categoryCount = 0;
    private $productCount = 0;

    public function form()
    {
        return view('tenant.import');
    }

    public function import(Request $request)
    {
        $request->validate([
            'sql_file' => 'required|file|mimes:sql,txt',
        ]);

        try {
            $sql = file_get_contents($request->file('sql_file')->getRealPath());
            $tenantId = tenant('id');
            $adminUser = auth()->id();

            DB::beginTransaction();

            // Import categories first
            $this->importCategories($sql, $tenantId);

            // Then import products
            $this->importProducts($sql, $tenantId, $adminUser);

            DB::commit();

            $message = sprintf(
                'Data imported successfully! %d categories and %d products added.',
                $this->categoryCount,
                $this->productCount
            );

            return redirect()->route('products.index')
                ->with('success', $message);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Import error: ' . $e->getMessage() . '\n' . $e->getTraceAsString());
            return back()->with('error', 'Import failed: ' . $e->getMessage());
        }
    }

    private function importCategories(string $sql, string $tenantId): void
    {
        preg_match_all(
            "/INSERT INTO \"categories\" VALUES \\((\\d+),'([^']+)'\\);/",
            $sql, $matches, PREG_SET_ORDER
        );

        foreach ($matches as $m) {
            Category::firstOrCreate(
                ['tenant_id' => $tenantId, 'name' => $m[2]],
                ['tenant_id' => $tenantId, 'name' => $m[2]]
            );
            $this->categoryCount++;
        }
    }

    private function importProducts(string $sql, string $tenantId, int $adminUser): void
    {
        // Regex explanation:
        // (1) id, (2) sku, (3) name, (4) price, (5) cost, (6-ignored) timestamp
        // (7) category, (8-ignored) description, (9) note, (10) uom, (11) altfactor
        // (12) altprice, (13) active
        preg_match_all(
            "/INSERT INTO \"products\" VALUES \\((\\d+),'([^']*?)','([^']*?)',([0-9.]+),([0-9.]+),'[^']*','([^']*?)','[^']*',(NULL|[^,]+),(NULL|[0-9.]+|[^,]+),(NULL|[0-9.]+),([0-9.]+),(NULL|[0-9.]+)\\);/",
            $sql, $matches, PREG_SET_ORDER
        );

        foreach ($matches as $m) {
            $id = (int)$m[1];
            $sku = $m[2];
            $name = $m[3];
            $price = (float)$m[4];
            $cost = (float)$m[5];
            $categoryName = $m[6];
            $note = $m[7] !== 'NULL' ? $m[7] : null;
            $uom = $m[8] !== 'NULL' ? (float)$m[8] : null;
            $altFactor = $m[9] !== 'NULL' ? (float)$m[9] : 1.0;
            $stock = (int)$cost;

            // Find category by name
            $category = Category::where('tenant_id', $tenantId)
                ->where('name', $categoryName)
                ->first();

            $product = Product::create([
                'tenant_id'           => $tenantId,
                'category_id'         => $category?->id,
                'sku'                 => $sku ?: null,
                'name'                => $name,
                'price'               => $price,
                'cost'                => $cost,
                'stock'               => $stock,
                'low_stock_threshold' => 10,
                'uom'                 => $uom,
                'alt_uom'             => null,
                'alt_factor'          => $altFactor,
                'alt_price'           => (float)$m[10],
                'is_active'           => (bool)$m[11],
            ]);

            if ($stock > 0) {
                StockLog::create([
                    'tenant_id'   => $tenantId,
                    'product_id'  => $product->id,
                    'action_by'   => $adminUser,
                    'old_stock'   => 0,
                    'new_stock'   => $stock,
                    'qty_changed' => $stock,
                    'action_type' => 'import',
                    'note'        => 'Imported from backup',
                ]);
            }

            $this->productCount++;
        }
    }
}

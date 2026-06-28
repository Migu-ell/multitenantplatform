<?php

namespace App\Http\Controllers\Tenant;

use App\Models\User;
use App\Models\Sale;
use App\Models\SaleItem;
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
        return view('app.products.import');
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

            $this->importCategories($sql, $tenantId);
            $productIdMap = $this->importProducts($sql, $tenantId, $adminUser);
            $this->importUsers($sql, $tenantId);
            $this->importSales($sql, $tenantId, $productIdMap);

            DB::commit();

            $message = sprintf(
                'Imported %d categories, %d products successfully.',
                $this->categoryCount,
                $this->productCount
            );

            return redirect()->route('app.products.index')
                ->with('success', $message);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Import error: ' . $e->getMessage());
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

    private function importProducts(string $sql, string $tenantId, int $adminUser): array
    {
        // Regex explanation:
        // (1) id, (2) sku, (3) name, (4) price, (5) cost, (6-ignored) timestamp
        // (7) category, (8-ignored) description, (9) note, (10) uom, (11) altfactor
        // (12) altprice, (13) active
        preg_match_all(
            "/INSERT INTO \"products\" VALUES \\((\\d+),'([^']*?)','([^']*?)',([0-9.]+),([0-9.]+),'[^']*','([^']*?)','[^']*',(NULL|[^,]+),(NULL|[0-9.]+|[^,]+),(NULL|[0-9.]+),([0-9.]+),(NULL|[0-9.]+)\\);/",
            $sql, $matches, PREG_SET_ORDER
        );

        $map = [];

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
            $map[(int)$m[1]] = $product->id;
            $this->productCount++;
        }
        return $map;
    }

    private function importUsers(string $sql, string $tenantId): void
    {
        preg_match_all(
            '/INSERT INTO "users" VALUES \((\d+),\'([^\']+)\',\'([^\']+)\',\'([^\']+)\',\'([^\']+)\',\'([^\']+)\',[^)]+\);/',
            $sql, $matches, PREG_SET_ORDER
        );

        foreach ($matches as $m) {
            $email = $m[3];
            $role  = strtolower($m[5]);

            $mappedRole = match($role) {
                'admin', 'store_manager' => 'shop_admin',
                'cashier'                => 'cashier',
                'technician'             => 'technician',
                default                  => 'cashier',
            };

            // Skip if already exists
            if (User::where('email', $email)->exists()) continue;

                User::create([
                'tenant_id' => $tenantId,
                'name'      => $m[2],
                'email'     => $email,
                'password'  => $m[4],
                'role'      => $mappedRole,
                'is_active' => true,
            ]);
        }
    }

    private function importSales(string $sql, string $tenantId, array $productIdMap): void
    {
        // Parse sales
        preg_match_all(
            '/INSERT INTO "sales" VALUES \((\d+),([\d.]+),\'([^\']+)\',(?:\'[^\']*\'|NULL),(?:\'[^\']*\'|NULL),\'([^\']+)\',([\d.]+),([\d.]+),([\d.]+),([\d.]+),([\d.]+),([\d.]+),([\d.]+),(\d+)\);/',
            $sql, $matches, PREG_SET_ORDER
        );

        $saleIdMap = [];

        foreach ($matches as $m) {
            $oldSaleId   = (int)$m[1];
            $cashierName = $m[3];
            $createdAt   = $m[4];
            $subtotal    = (float)$m[5];
            $discount    = (float)$m[6];
            $vat         = (float)$m[7];
            $total       = (float)$m[8];
            $amountPaid  = (float)$m[9];
            $change      = (float)$m[10];
            $isVoid      = (bool)$m[12];

            if ($isVoid) continue;

            // Find cashier by name
            $cashier   = \App\Models\User::where('tenant_id', $tenantId)
                            ->where('name', $cashierName)->first();
            $cashierId = $cashier?->id ?? auth()->id();

            $saleId = DB::table('sales')->insertGetId([
                'tenant_id'       => $tenantId,
                'cashier_id'      => $cashierId,
                'customer_id'     => null,
                'subtotal'        => $subtotal,
                'discount_amount' => $discount,
                'vat_amount'      => $vat,
                'total_amount'    => $total,
                'amount_paid'     => $amountPaid,
                'change_amount'   => $change,
                'payment_method'  => 'cash',
                'created_at'      => $createdAt,
                'updated_at'      => $createdAt,
            ]);

            $saleIdMap[$oldSaleId] = $saleId;
        }

        // Parse sale items
        preg_match_all(
            '/INSERT INTO "sales_items" VALUES \((\d+),(\d+),(\d+),\'([^\']*)\',\'([^\']*)\',(\d+),(?:NULL|[\d.]+),([\d.]+),\'([^\']*)\',([^)]+)\);/',
            $sql, $items, PREG_SET_ORDER
        );

        foreach ($items as $item) {
            $oldSaleId    = (int)$item[2];
            $oldProductId = (int)$item[3];
            $name         = $item[5];
            $quantity     = (int)$item[6];
            $lineTotal    = (float)$item[7];
            $uom          = $item[8] ?: null;
            $unitPrice    = (float)$item[9];

            // Skip if sale wasn't imported
            if (!isset($saleIdMap[$oldSaleId])) continue;

            $newProductId = $productIdMap[$oldProductId] ?? null;

            \App\Models\SaleItem::create([
                'sale_id'    => $saleIdMap[$oldSaleId],
                'product_id' => $newProductId,
                'name'       => $name,
                'uom'        => $uom,
                'quantity'   => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ]);
        }
    }
}

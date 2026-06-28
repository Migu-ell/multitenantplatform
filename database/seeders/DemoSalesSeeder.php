<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DemoSalesSeeder extends Seeder
{
    public function run(): void
    {
        $tenantId = $this->resolveTenantId();

        if (! $tenantId) {
            $this->command?->error('No tenant found to seed. Set DEMO_TENANT_ID or create a cessnet domain.');
            return;
        }

        $cashierIds = User::where('tenant_id', $tenantId)
            ->whereIn('role', ['cashier', 'shop_admin'])
            ->pluck('id');

        if ($cashierIds->isEmpty()) {
            $this->command?->error('No cashier or shop admin found for this tenant.');
            return;
        }

        $startDate = Carbon::parse(env('DEMO_SALES_START', '2026-04-01'))->startOfDay();
        $endDate = Carbon::parse(env('DEMO_SALES_END', now()->toDateString()))->endOfDay();

        $existingDates = Sale::where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->selectRaw('DATE(created_at) as sale_date')
            ->groupBy('sale_date')
            ->pluck('sale_date')
            ->all();

        $existingDateMap = array_fill_keys($existingDates, true);

        $printingCategoryIds = Category::where('tenant_id', $tenantId)
            ->where('name', 'like', '%Printing%')
            ->pluck('id');

        $hardwareCategoryIds = Category::where('tenant_id', $tenantId)
            ->where(function ($query) {
                $query->where('name', 'like', '%Computer Parts%')
                    ->orWhere('name', 'like', '%Printer - Ink%')
                    ->orWhere('name', 'like', '%Accessories%');
            })
            ->pluck('id');

        $printingProducts = Product::where('tenant_id', $tenantId)
            ->when($printingCategoryIds->isNotEmpty(), function ($query) use ($printingCategoryIds) {
                $query->whereIn('category_id', $printingCategoryIds);
            })
            ->get();

        $preferredPrintingProducts = $this->filterProducts($printingProducts, [
            'xerox', 'print', 'laminate', 'scan', 'tarp'
        ]);
        $xeroxProduct = $preferredPrintingProducts
            ->first(fn ($product) => str_contains(strtolower($product->name), 'xerox'));
        $printTextProduct = $preferredPrintingProducts
            ->first(fn ($product) => str_contains(strtolower($product->name), 'print text'));

        $printingProductsForRandom = $printingProducts;
        if ($printTextProduct) {
            $printingProductsForRandom = $printingProducts
                ->reject(fn ($product) => $product->id === $printTextProduct->id)
                ->values();
        }
        if ($printingProductsForRandom->isEmpty()) {
            $printingProductsForRandom = $printingProducts;
        }

        $hardwareProducts = Product::where('tenant_id', $tenantId)
            ->when($hardwareCategoryIds->isNotEmpty(), function ($query) use ($hardwareCategoryIds) {
                $query->whereIn('category_id', $hardwareCategoryIds);
            })
            ->get();

        $hardwareGroups = $this->groupHardwareProducts($hardwareProducts);
        $partsProducts = $this->combinePartsProducts($hardwareGroups, $hardwareProducts);

        if ($printingProducts->isEmpty() && $hardwareProducts->isEmpty()) {
            $this->command?->error('No products found to seed sales for this tenant.');
            return;
        }

        $recentStart = Carbon::parse(env('DEMO_RECENT_START', now()->subDays(29)->toDateString()))->startOfDay();
        $recentEnd = Carbon::parse(env('DEMO_RECENT_END', now()->toDateString()))->endOfDay();
        $printTextDailyMin = (int) env('DEMO_PRINT_TEXT_DAILY_MIN', 20);
        $printTextDailyMax = (int) env('DEMO_PRINT_TEXT_DAILY_MAX', 40);
        $printTextLowMin = (int) env('DEMO_PRINT_TEXT_LOW_MIN', 8);
        $printTextLowMax = (int) env('DEMO_PRINT_TEXT_LOW_MAX', 12);
        $printTextLowDays = (int) env('DEMO_PRINT_TEXT_LOW_DAYS', 2);
        $recentXeroxTarget = (int) env('DEMO_RECENT_XEROX_UNITS', 1000);
        $recentHardwareTarget = (int) env('DEMO_RECENT_HARDWARE_UNITS', 60);

        $boostStart = Carbon::parse(env('DEMO_HARDWARE_BOOST_START', '2026-01-01'))->startOfDay();
        $boostEnd = Carbon::parse(env('DEMO_HARDWARE_BOOST_END', '2026-05-01'))->endOfDay();
        $boostTargetUnits = (int) env('DEMO_HARDWARE_BOOST_UNITS', 100);

        $current = $startDate->copy();
        $createdCount = 0;

        DB::beginTransaction();

        try {
            if ($hardwareProducts->isNotEmpty()) {
                $createdCount += $this->seedHardwareBoost(
                    $tenantId,
                    $cashierIds,
                    $hardwareGroups,
                    $boostStart,
                    $boostEnd,
                    $boostTargetUnits
                );
            }

            if ($printTextProduct) {
                $createdCount += $this->normalizeRecentPrintTextSales(
                    $tenantId,
                    $cashierIds,
                    $printTextProduct,
                    $recentStart,
                    $recentEnd,
                    $printTextDailyMin,
                    $printTextDailyMax,
                    $printTextLowMin,
                    $printTextLowMax,
                    $printTextLowDays
                );
            }

            if ($xeroxProduct && $recentXeroxTarget > 0) {
                $createdCount += $this->seedProductUnitTarget(
                    $tenantId,
                    $cashierIds,
                    $xeroxProduct,
                    $recentStart,
                    $recentEnd,
                    $recentXeroxTarget,
                    10,
                    30
                );
            }

            if ($hardwareProducts->isNotEmpty() && $recentHardwareTarget > 0) {
                $createdCount += $this->seedHardwareRecentBoost(
                    $tenantId,
                    $cashierIds,
                    $hardwareGroups,
                    $recentStart,
                    $recentEnd,
                    $recentHardwareTarget
                );
            }

            while ($current->lte($endDate)) {
                $dateKey = $current->format('Y-m-d');

                if (! isset($existingDateMap[$dateKey])) {
                    $dailyPrintSales = random_int(3, 7);
                    for ($i = 0; $i < $dailyPrintSales; $i++) {
                        $createdCount += $this->createRandomSale(
                            $tenantId,
                            $cashierIds,
                            $printingProductsForRandom->isEmpty() ? $hardwareProducts : $printingProductsForRandom,
                            $current,
                            1,
                            3,
                            1,
                            1,
                            true
                        );
                    }
                }

                $dayOfWeek = $current->dayOfWeek;

                if ($xeroxProduct && in_array($dayOfWeek, [1, 3, 5], true)) {
                    $xeroxQty = random_int(5, 15);
                    $unitPrice = (float) $xeroxProduct->price;
                    $createdCount += $this->createSaleFromItems(
                        $tenantId,
                        $cashierIds,
                        [[
                            'product_id' => $xeroxProduct->id,
                            'name' => $xeroxProduct->name,
                            'uom' => $xeroxProduct->uom,
                            'quantity' => $xeroxQty,
                            'unit_price' => $unitPrice,
                            'line_total' => $unitPrice * $xeroxQty,
                        ]],
                        $current
                    );
                }

                if (! $hardwareProducts->isEmpty()) {
                    if ($dayOfWeek === 3) {
                        $createdCount += $this->createBuildSale(
                            $tenantId,
                            $cashierIds,
                            $hardwareGroups,
                            $hardwareProducts,
                            $current
                        );
                    }

                    if (in_array($dayOfWeek, [2, 5], true)) {
                        $createdCount += $this->createRandomSale(
                            $tenantId,
                            $cashierIds,
                            $partsProducts,
                            $current,
                            2,
                            3,
                            1,
                            2
                        );
                    }
                }

                $current->addDay();
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Demo sales seeding failed: ' . $e->getMessage());
            throw $e;
        }

        $this->command?->info("Demo sales seeded: {$createdCount} sales created.");
    }

    private function resolveTenantId(): ?string
    {
        $tenantId = env('DEMO_TENANT_ID');
        if ($tenantId) {
            return $tenantId;
        }

        $domainMatch = DB::table('domains')
            ->where('domain', 'like', '%cessnet%')
            ->value('tenant_id');

        return $domainMatch ?: DB::table('tenants')->value('id');
    }

    private function groupHardwareProducts($hardwareProducts): array
    {
        $products = collect($hardwareProducts);

        return [
            'cpu' => $this->filterProducts($products, ['cpu', 'processor', 'ryzen', 'intel', 'i3', 'i5', 'i7', 'i9']),
            'mobo' => $this->filterProducts($products, ['mobo', 'motherboard', 'b450', 'b550', 'a520', 'h510', 'h610', 'gigabyte', 'msi', 'asus', 'asrock']),
            'ram' => $this->filterProducts($products, ['ram', 'ddr', 'memory']),
            'psu' => $this->filterProducts($products, ['psu', 'power supply', 'power', 'true rated', 'bronze', 'silver', 'gold']),
            'storage' => $this->filterProducts($products, ['ssd', 'hdd', 'nvme', 'm.2', 'hard drive', 'storage']),
            'gpu' => $this->filterProducts($products, ['gpu', 'graphics', 'video card', 'rtx', 'gtx', 'radeon']),
            'case' => $this->filterProducts($products, ['case', 'chassis', 'tower']),
        ];
    }

    private function filterProducts($products, array $keywords)
    {
        return collect($products)->filter(function ($product) use ($keywords) {
            $haystack = strtolower(trim($product->name . ' ' . ($product->sku ?? '')));
            return Str::contains($haystack, $keywords);
        })->values();
    }

    private function combinePartsProducts(array $hardwareGroups, $hardwareProducts)
    {
        $partsProducts = collect()
            ->merge($hardwareGroups['storage'] ?? [])
            ->merge($hardwareGroups['psu'] ?? [])
            ->merge($hardwareGroups['mobo'] ?? [])
            ->merge($hardwareGroups['cpu'] ?? [])
            ->merge($hardwareGroups['ram'] ?? [])
            ->unique('id')
            ->values();

        if ($partsProducts->isEmpty()) {
            $partsProducts = collect($hardwareProducts);
        }

        return $partsProducts;
    }

    private function seedHardwareBoost(
        string $tenantId,
        $cashierIds,
        array $hardwareGroups,
        Carbon $startDate,
        Carbon $endDate,
        int $targetUnits
    ): int {
        $boostedSales = 0;
        $groupsToBoost = [
            'storage' => 'Storage',
            'ram' => 'RAM',
            'cpu' => 'CPU',
            'mobo' => 'Motherboard',
            'psu' => 'PSU',
        ];

        foreach ($groupsToBoost as $groupKey => $label) {
            $products = $hardwareGroups[$groupKey] ?? collect();
            if ($products->isEmpty()) {
                continue;
            }

            $productIds = $products->pluck('id');
            $existingUnits = (int) SaleItem::whereIn('product_id', $productIds)
                ->whereHas('sale', function ($query) use ($tenantId, $startDate, $endDate) {
                    $query->where('tenant_id', $tenantId)
                        ->whereBetween('created_at', [$startDate, $endDate]);
                })
                ->sum('quantity');

            $remainingUnits = max(0, $targetUnits - $existingUnits);

            while ($remainingUnits > 0) {
                $product = $products->random();
                $qty = 1;

                if (in_array($groupKey, ['ram', 'storage'], true)) {
                    $qty = min($remainingUnits, random_int(1, 2));
                }

                $unitPrice = (float) $product->price;
                $items = [[
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'uom' => $product->uom,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $unitPrice * $qty,
                ]];

                $this->createSaleFromItems(
                    $tenantId,
                    $cashierIds,
                    $items,
                    $this->randomDateBetween($startDate, $endDate)
                );

                $remainingUnits -= $qty;
                $boostedSales++;
            }
        }

        return $boostedSales;
    }

    private function seedProductUnitTarget(
        string $tenantId,
        $cashierIds,
        Product $product,
        Carbon $startDate,
        Carbon $endDate,
        int $targetUnits,
        int $minQty,
        int $maxQty
    ): int {
        $existingUnits = (int) SaleItem::where('product_id', $product->id)
            ->whereHas('sale', function ($query) use ($tenantId, $startDate, $endDate) {
                $query->where('tenant_id', $tenantId)
                    ->whereBetween('created_at', [$startDate, $endDate]);
            })
            ->sum('quantity');

        $remainingUnits = max(0, $targetUnits - $existingUnits);
        $salesCreated = 0;

        while ($remainingUnits > 0) {
            $qty = min($remainingUnits, random_int($minQty, $maxQty));
            $unitPrice = (float) $product->price;

            $this->createSaleFromItems(
                $tenantId,
                $cashierIds,
                [[
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'uom' => $product->uom,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $unitPrice * $qty,
                ]],
                $this->randomDateBetween($startDate, $endDate)
            );

            $remainingUnits -= $qty;
            $salesCreated++;
        }

        return $salesCreated;
    }

    private function normalizeRecentPrintTextSales(
        string $tenantId,
        $cashierIds,
        Product $product,
        Carbon $startDate,
        Carbon $endDate,
        int $dailyMin,
        int $dailyMax,
        int $lowMin,
        int $lowMax,
        int $lowDaysPerWeek
    ): int {
        $saleIds = SaleItem::where('product_id', $product->id)
            ->whereHas('sale', function ($query) use ($tenantId, $startDate, $endDate) {
                $query->where('tenant_id', $tenantId)
                    ->whereBetween('created_at', [$startDate, $endDate]);
            })
            ->pluck('sale_id')
            ->unique()
            ->values();

        SaleItem::where('product_id', $product->id)
            ->whereHas('sale', function ($query) use ($tenantId, $startDate, $endDate) {
                $query->where('tenant_id', $tenantId)
                    ->whereBetween('created_at', [$startDate, $endDate]);
            })
            ->delete();

        foreach ($saleIds as $saleId) {
            $this->recalculateSaleTotals((int) $saleId);
        }

        $current = $startDate->copy();
        $salesCreated = 0;

        while ($current->lte($endDate)) {
            $useLow = random_int(1, 7) <= max(1, $lowDaysPerWeek);
            $qty = $useLow
                ? random_int($lowMin, $lowMax)
                : random_int($dailyMin, $dailyMax);

            $unitPrice = (float) $product->price;

            $this->createSaleFromItems(
                $tenantId,
                $cashierIds,
                [[
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'uom' => $product->uom,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $unitPrice * $qty,
                ]],
                $this->randomDateBetween($startDate, $endDate)
            );

            $salesCreated++;
            $current->addDay();
        }

        return $salesCreated;
    }

    private function recalculateSaleTotals(int $saleId): void
    {
        $items = SaleItem::where('sale_id', $saleId)->get();

        if ($items->isEmpty()) {
            Sale::where('id', $saleId)->delete();
            return;
        }

        $subtotal = (float) $items->sum('line_total');
        $vatAmount = round($subtotal * 0.12, 2);
        $totalAmount = $subtotal + $vatAmount;

        Sale::where('id', $saleId)->update([
            'subtotal' => $subtotal,
            'discount_amount' => 0,
            'vat_amount' => $vatAmount,
            'total_amount' => $totalAmount,
            'amount_paid' => $totalAmount,
            'change_amount' => 0,
        ]);
    }

    private function seedHardwareRecentBoost(
        string $tenantId,
        $cashierIds,
        array $hardwareGroups,
        Carbon $startDate,
        Carbon $endDate,
        int $targetUnits
    ): int {
        $boostedSales = 0;
        $groupsToBoost = ['storage', 'ram', 'cpu', 'mobo', 'psu'];

        foreach ($groupsToBoost as $groupKey) {
            $products = $hardwareGroups[$groupKey] ?? collect();
            if ($products->isEmpty()) {
                continue;
            }

            $productIds = $products->pluck('id');
            $existingUnits = (int) SaleItem::whereIn('product_id', $productIds)
                ->whereHas('sale', function ($query) use ($tenantId, $startDate, $endDate) {
                    $query->where('tenant_id', $tenantId)
                        ->whereBetween('created_at', [$startDate, $endDate]);
                })
                ->sum('quantity');

            $remainingUnits = max(0, $targetUnits - $existingUnits);

            while ($remainingUnits > 0) {
                $product = $products->random();
                $qty = 1;

                if (in_array($groupKey, ['ram', 'storage'], true)) {
                    $qty = min($remainingUnits, random_int(1, 2));
                }

                $unitPrice = (float) $product->price;

                $this->createSaleFromItems(
                    $tenantId,
                    $cashierIds,
                    [[
                        'product_id' => $product->id,
                        'name' => $product->name,
                        'uom' => $product->uom,
                        'quantity' => $qty,
                        'unit_price' => $unitPrice,
                        'line_total' => $unitPrice * $qty,
                    ]],
                    $this->randomDateBetween($startDate, $endDate)
                );

                $remainingUnits -= $qty;
                $boostedSales++;
            }
        }

        return $boostedSales;
    }

    private function randomDateBetween(Carbon $startDate, Carbon $endDate): Carbon
    {
        $start = $startDate->copy()->startOfDay()->timestamp;
        $end = $endDate->copy()->endOfDay()->timestamp;
        $random = random_int($start, $end);

        return Carbon::createFromTimestamp($random);
    }

    private function createBuildSale(
        string $tenantId,
        $cashierIds,
        array $hardwareGroups,
        $hardwareProducts,
        Carbon $day
    ): int {
        $requiredGroups = ['mobo', 'cpu', 'ram', 'psu', 'storage'];
        $optionalGroups = ['gpu', 'case'];
        $selectedItems = [];
        $usedIds = [];

        foreach ($requiredGroups as $groupKey) {
            $product = $this->pickProduct($hardwareGroups[$groupKey] ?? collect(), $hardwareProducts, $usedIds);
            if ($product) {
                $selectedItems[] = ['product' => $product, 'quantity' => 1];
                $usedIds[] = $product->id;
            }
        }

        foreach ($optionalGroups as $groupKey) {
            if (random_int(1, 100) <= 50) {
                $product = $this->pickProduct($hardwareGroups[$groupKey] ?? collect(), $hardwareProducts, $usedIds);
                if ($product) {
                    $selectedItems[] = ['product' => $product, 'quantity' => 1];
                    $usedIds[] = $product->id;
                }
            }
        }

        if (empty($selectedItems)) {
            return 0;
        }

        return $this->createSaleFromItems($tenantId, $cashierIds, $selectedItems, $day);
    }

    private function pickProduct($preferred, $fallback, array $excludedIds)
    {
        $preferredPool = collect($preferred)->reject(function ($product) use ($excludedIds) {
            return in_array($product->id, $excludedIds, true);
        });

        if ($preferredPool->isNotEmpty()) {
            return $preferredPool->random();
        }

        $fallbackPool = collect($fallback)->reject(function ($product) use ($excludedIds) {
            return in_array($product->id, $excludedIds, true);
        });

        return $fallbackPool->isEmpty() ? null : $fallbackPool->random();
    }

    private function createRandomSale(
        string $tenantId,
        $cashierIds,
        $products,
        Carbon $day,
        int $minItems,
        int $maxItems,
        int $minQty,
        int $maxQty,
        bool $priceBasedQty = false
    ): int {
        $products = collect($products);
        if ($products->isEmpty()) {
            return 0;
        }

        $itemsCount = min(random_int($minItems, $maxItems), $products->count());
        $selected = $products->count() <= $itemsCount
            ? $products
            : $products->random($itemsCount);

        $selected = $selected instanceof \Illuminate\Support\Collection
            ? $selected
            : collect([$selected]);

        $items = [];
        foreach ($selected as $product) {
            $quantity = $priceBasedQty
                ? ($product->price <= 50 ? random_int(1, 20) : random_int(1, 3))
                : random_int($minQty, $maxQty);
            $unitPrice = (float) $product->price;
            $lineTotal = $unitPrice * $quantity;

            $items[] = [
                'product_id' => $product->id,
                'name' => $product->name,
                'uom' => $product->uom,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];
        }

        return $this->createSaleFromItems($tenantId, $cashierIds, $items, $day);
    }

    private function createSaleFromItems(string $tenantId, $cashierIds, array $items, Carbon $day): int
    {
        if (empty($items)) {
            return 0;
        }

        $subtotal = array_sum(array_column($items, 'line_total'));

        if ($subtotal <= 0) {
            return 0;
        }

        $vatAmount = round($subtotal * 0.12, 2);
        $totalAmount = $subtotal + $vatAmount;

        $time = $day->copy()->setTime(
            random_int(9, 18),
            random_int(0, 59),
            random_int(0, 59)
        );

        return $this->persistSale($tenantId, $cashierIds->random(), $items, $time, $vatAmount, $totalAmount);
    }

    private function persistSale(
        string $tenantId,
        int $cashierId,
        array $items,
        Carbon $time,
        float $vatAmount,
        float $totalAmount
    ): int {
        $subtotal = array_sum(array_column($items, 'line_total'));

        $sale = new Sale([
            'tenant_id' => $tenantId,
            'cashier_id' => $cashierId,
            'customer_id' => null,
            'quotation_id' => null,
            'subtotal' => $subtotal,
            'discount_amount' => 0,
            'vat_amount' => $vatAmount,
            'total_amount' => $totalAmount,
            'amount_paid' => $totalAmount,
            'change_amount' => 0,
            'payment_method' => $this->pickPaymentMethod(),
        ]);

        $sale->created_at = $time;
        $sale->updated_at = $time;
        $sale->save();

        foreach ($items as $item) {
            $saleItem = new SaleItem([
                'sale_id' => $sale->id,
                'product_id' => $item['product_id'],
                'name' => $item['name'],
                'uom' => $item['uom'],
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'line_total' => $item['line_total'],
            ]);
            $saleItem->created_at = $time;
            $saleItem->updated_at = $time;
            $saleItem->save();
        }

        return 1;
    }

    private function pickPaymentMethod(): string
    {
        $roll = random_int(1, 100);
        if ($roll <= 80) {
            return 'cash';
        }
        if ($roll <= 95) {
            return 'gcash';
        }
        return 'card';
    }
}

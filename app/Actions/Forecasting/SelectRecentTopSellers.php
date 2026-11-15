<?php

declare(strict_types=1);

namespace App\Actions\Forecasting;

use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class SelectRecentTopSellers
{
    public function execute(CarbonImmutable $yesterday): Collection
    {
        $historyStart = $yesterday->subDays(364)->startOfDay()->utc()->format('Y-m-d H:i:s');
        $historyEnd = $yesterday->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s');
        $recentStart = $yesterday->subDays(29)->toDateString();
        $eligibleStart = $yesterday->subDays(55)->toDateString();
        $day = 'DATE(DATE_ADD(COALESCE(sales.occurred_at, sales.created_at), INTERVAL 8 HOUR))';

        return Product::query()
            ->join('sale_items', 'sale_items.product_id', '=', 'products.id')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('products.is_active', true)
            ->where('products.is_draft', false)
            ->where('products.tracks_stock', true)
            ->whereRaw('COALESCE(sales.occurred_at, sales.created_at) >= ?', [$historyStart])
            ->whereRaw('COALESCE(sales.occurred_at, sales.created_at) < ?', [$historyEnd])
            ->groupBy('products.id', 'products.name', 'products.sku')
            ->select(['products.id', 'products.name', 'products.sku'])
            ->selectRaw("SUM(CASE WHEN {$day} >= ? THEN sale_items.quantity ELSE 0 END) AS units_sold_30d", [$recentStart])
            ->havingRaw("MIN({$day}) <= ?", [$eligibleStart])
            ->havingRaw("COUNT(DISTINCT CASE WHEN sale_items.quantity > 0 THEN {$day} END) >= 14")
            ->orderByDesc('units_sold_30d')
            ->orderBy('products.id')
            ->limit(10)
            ->get();
    }
}

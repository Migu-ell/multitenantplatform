<?php

declare(strict_types=1);

namespace App\Actions\Forecasting;

use App\Models\SaleItem;
use Carbon\CarbonImmutable;

final class BuildProductHistory
{
    public function execute(string $productId, ?CarbonImmutable $end = null): array
    {
        // Use complete Manila calendar days only. Receipt time is the historical fallback.
        $end ??= CarbonImmutable::now('Asia/Manila')->startOfDay()->subDay();
        $start = $end->subDays(364);
        $rows = SaleItem::query()->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sale_items.product_id', $productId)
            ->whereRaw('COALESCE(sales.occurred_at, sales.created_at) >= ?', [$start->utc()->format('Y-m-d H:i:s')])
            ->whereRaw('COALESCE(sales.occurred_at, sales.created_at) < ?', [$end->addDay()->utc()->format('Y-m-d H:i:s')])
            ->selectRaw('DATE(DATE_ADD(COALESCE(sales.occurred_at, sales.created_at), INTERVAL 8 HOUR)) AS day, SUM(sale_items.quantity) AS quantity')
            ->groupBy('day')->orderBy('day')->pluck('quantity', 'day');
        if ($rows->isEmpty()) {
            return [];
        }
        $history = [];
        for ($day = CarbonImmutable::parse($rows->keys()->first(), 'Asia/Manila'); $day->lte($end); $day = $day->addDay()) {
            $history[] = ['date' => $day->toDateString(), 'quantity' => (float) ($rows[$day->toDateString()] ?? 0)];
        }

        return $history;
    }
}

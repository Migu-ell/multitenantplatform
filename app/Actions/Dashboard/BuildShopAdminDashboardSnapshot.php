<?php

declare(strict_types=1);

namespace App\Actions\Dashboard;

use App\Models\Customer;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class BuildShopAdminDashboardSnapshot
{
    public const POLL_AFTER_SECONDS = 10;

    public const TIME_ZONE = 'Asia/Manila';

    private const REPAIR_STATUSES = [
        'pending',
        'in_progress',
        'completed',
        'released',
    ];

    /**
     * @return array{
     *     data: array{
     *         sales_today: array{amount: string, transaction_count: int},
     *         queues: array{low_stock_product_count: int, ongoing_repair_count: int},
     *         recent_sales: list<array{
     *             id: int,
     *             customer_name: string,
     *             summary_only: bool,
     *             amount: string,
     *             item_count: int,
     *             payment_method: string,
     *             occurred_at: string,
     *             recorded_at: string
     *         }>,
     *         recent_repairs: list<array{
     *             id: int,
     *             customer_name: string,
     *             device: string,
     *             status: string,
     *             technician_name: string,
     *             updated_at: string
     *         }>
     *     },
     *     meta: array{
     *         business_date: string,
     *         time_zone: string,
     *         snapshot_at: string,
     *         poll_after_seconds: int
     *     }
     * }
     */
    public function execute(): array
    {
        $snapshotAt = CarbonImmutable::now(self::TIME_ZONE);
        $dayStartsAt = $snapshotAt->startOfDay()->utc();
        $dayEndsAt = $snapshotAt->addDay()->startOfDay()->utc();

        return DB::connection('tenant')->transaction(function () use (
            $snapshotAt,
            $dayStartsAt,
            $dayEndsAt,
        ): array {
            $salesToday = Sale::query()
                ->selectRaw('COALESCE(SUM(total_amount), 0.00) AS amount, COUNT(*) AS transaction_count')
                ->occurredBetween($dayStartsAt, $dayEndsAt)
                ->firstOrFail();

            $lowStockProductCount = Product::query()
                ->where('is_active', true)
                ->where('tracks_stock', true)
                ->whereColumn('stock', '<=', 'low_stock_threshold')
                ->count();

            $ongoingRepairCount = RepairJob::query()
                ->whereIn('status', ['pending', 'in_progress'])
                ->count();

            $recentSales = $this->recentSales();
            $recentRepairs = $this->recentRepairs();

            return [
                'data' => [
                    'sales_today' => [
                        'amount' => $this->moneyString($salesToday->getAttribute('amount')),
                        'transaction_count' => (int) $salesToday->getAttribute('transaction_count'),
                    ],
                    'queues' => [
                        'low_stock_product_count' => $lowStockProductCount,
                        'ongoing_repair_count' => $ongoingRepairCount,
                    ],
                    'recent_sales' => $recentSales,
                    'recent_repairs' => $recentRepairs,
                ],
                'meta' => [
                    'business_date' => $snapshotAt->toDateString(),
                    'time_zone' => self::TIME_ZONE,
                    'snapshot_at' => $snapshotAt->toIso8601String(),
                    'poll_after_seconds' => self::POLL_AFTER_SECONDS,
                ],
            ];
        });
    }

    /**
     * @return list<array{
     *     id: int,
     *     customer_name: string,
     *     summary_only: bool,
     *     amount: string,
     *     item_count: int,
     *     payment_method: string,
     *     occurred_at: string,
     *     recorded_at: string
     * }>
     */
    private function recentSales(): array
    {
        $salesTable = (new Sale)->getTable();
        $customersTable = (new Customer)->getTable();
        $saleItemsTable = (new SaleItem)->getTable();

        return Sale::query()
            ->select([
                "{$salesTable}.id",
                "{$salesTable}.historical_sale_id",
                "{$salesTable}.total_amount",
                "{$salesTable}.payment_method",
                "{$salesTable}.occurred_at",
                "{$salesTable}.created_at",
                "{$customersTable}.name as customer_name",
            ])
            ->selectSub(
                SaleItem::query()
                    ->selectRaw('COALESCE(SUM(quantity), 0)')
                    ->whereColumn("{$saleItemsTable}.sale_id", "{$salesTable}.id"),
                'item_count',
            )
            ->leftJoin(
                $customersTable,
                "{$customersTable}.id",
                '=',
                "{$salesTable}.customer_id",
            )
            ->latestOccurrence()
            ->limit(6)
            ->get()
            ->map(function (Sale $sale): array {
                $recordedAt = $sale->created_at;

                if ($recordedAt === null) {
                    throw new RuntimeException('A recorded sale is missing its creation timestamp.');
                }

                $occurredAt = $sale->saleTime();

                if ($occurredAt === null) {
                    throw new RuntimeException('A recorded sale is missing its occurrence timestamp.');
                }

                return [
                    'id' => (int) $sale->getKey(),
                    'customer_name' => (string) ($sale->getAttribute('customer_name') ?: 'Walk-in customer'),
                    'summary_only' => $sale->historical_sale_id !== null,
                    'amount' => $this->moneyString($sale->total_amount),
                    'item_count' => (int) $sale->getAttribute('item_count'),
                    'payment_method' => (string) $sale->payment_method,
                    'occurred_at' => $occurredAt->utc()->toISOString(),
                    'recorded_at' => $recordedAt
                        ->toImmutable()
                        ->utc()
                        ->toISOString(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array{
     *     id: int,
     *     customer_name: string,
     *     device: string,
     *     status: string,
     *     technician_name: string,
     *     updated_at: string
     * }>
     */
    private function recentRepairs(): array
    {
        $repairJobsTable = (new RepairJob)->getTable();
        $customersTable = (new Customer)->getTable();
        $usersTable = (new User)->getTable();

        return RepairJob::query()
            ->select([
                "{$repairJobsTable}.id",
                "{$repairJobsTable}.device",
                "{$repairJobsTable}.status",
                "{$repairJobsTable}.updated_at",
                "{$customersTable}.name as customer_name",
                "{$usersTable}.name as technician_name",
            ])
            ->leftJoin(
                $customersTable,
                "{$customersTable}.id",
                '=',
                "{$repairJobsTable}.customer_id",
            )
            ->leftJoin(
                $usersTable,
                "{$usersTable}.id",
                '=',
                "{$repairJobsTable}.technician_id",
            )
            ->whereIn("{$repairJobsTable}.status", self::REPAIR_STATUSES)
            ->orderByDesc("{$repairJobsTable}.updated_at")
            ->orderByDesc("{$repairJobsTable}.id")
            ->limit(6)
            ->get()
            ->map(function (RepairJob $repairJob): array {
                $updatedAt = $repairJob->updated_at;

                if ($updatedAt === null) {
                    throw new RuntimeException('A repair job is missing its update timestamp.');
                }

                return [
                    'id' => (int) $repairJob->getKey(),
                    'customer_name' => (string) ($repairJob->getAttribute('customer_name') ?: 'Customer not recorded'),
                    'device' => (string) $repairJob->device,
                    'status' => (string) $repairJob->status,
                    'technician_name' => (string) ($repairJob->getAttribute('technician_name') ?: 'Unassigned'),
                    'updated_at' => $updatedAt
                        ->toImmutable()
                        ->utc()
                        ->toISOString(),
                ];
            })
            ->values()
            ->all();
    }

    private function moneyString(mixed $amount): string
    {
        $value = (string) ($amount ?? '0');

        if (preg_match('/\A(-?)([0-9]+)(?:\.([0-9]+))?\z/', $value, $matches) !== 1) {
            throw new RuntimeException('A persisted sale amount is not a decimal value.');
        }

        $whole = ltrim($matches[2], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($matches[3] ?? '', 2, '0');

        return $matches[1].$whole.'.'.substr($fraction, 0, 2);
    }
}

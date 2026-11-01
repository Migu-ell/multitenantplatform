<?php

declare(strict_types=1);

namespace App\Actions\Testing;

use App\Actions\Sales\SyncOfflineSaleAction;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use App\Services\Forecasting\ForecastCache;
use App\Support\Sales\ProductSaleIdentity;
use App\Support\Sales\TenantSalesTax;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Add a repeatable fictional catalog and sales without changing existing business rows. */
final class AppendSyntheticSales
{
    private const CHUNK_SIZE = 100;

    public function __construct(
        private readonly SyncOfflineSaleAction $sync,
        private readonly TenantSalesTax $tax,
        private readonly ForecastCache $forecastCache,
    ) {}

    /**
     * @param  array<string, mixed>  $profile
     * @param  null|callable(array<string, mixed>):void  $checkpoint  Called only after a committed chunk.
     * @return array<string, mixed>
     */
    public function execute(User $actor, array $profile, ?callable $checkpoint = null): array
    {
        $profile = $this->validateProfile($profile, $actor);
        $tenantId = $profile['tenant_id'];
        $batch = $profile['batch'];
        $productCount = $profile['product_count'];
        $salesTarget = $profile['sales'];
        $openingStock = $this->openingStock($profile);
        $products = $this->catalog($actor, $profile, $openingStock);
        $this->verifyExistingSales($profile, $products, $openingStock);
        $created = 0;
        $replayed = 0;
        $lines = 0;
        $totalCents = 0;
        $unitsByProduct = array_fill_keys(array_keys($products), 0);
        $expectedStockLogs = 0;

        for ($first = 1; $first <= $salesTarget; $first += self::CHUNK_SIZE) {
            $last = min($salesTarget, $first + self::CHUNK_SIZE - 1);
            $chunk = ForecastCache::withoutAutomaticInvalidation(fn (): array => DB::connection('tenant')->transaction(function () use (
                $actor, $profile, $products, $first, $last
            ): array {
                $result = ['created' => 0, 'replayed' => 0, 'lines' => 0, 'total_cents' => 0, 'units' => [], 'stock_logs' => 0];
                for ($sequence = $first; $sequence <= $last; $sequence++) {
                    [$payload, $quantities] = $this->salePayload($profile, $products, $sequence);
                    $outcome = $this->sync->execute($payload, $actor);
                    $sale = $outcome->sale;
                    $result[$outcome->replayed ? 'replayed' : 'created']++;
                    $result['lines'] += count($quantities);
                    $result['total_cents'] += $this->cents((string) $sale->total_amount);
                    foreach ($quantities as $productId => $quantity) {
                        $result['units'][$productId] = ($result['units'][$productId] ?? 0) + $quantity;
                        if ($products[$productId]->tracks_stock) {
                            $result['stock_logs']++;
                        }
                    }
                }
                if ($result['created'] > 0) {
                    $this->forecastCache->invalidateTenant($profile['tenant_id']);
                }

                return $result;
            }, 3));

            $created += $chunk['created'];
            $replayed += $chunk['replayed'];
            $lines += $chunk['lines'];
            $totalCents += $chunk['total_cents'];
            $expectedStockLogs += $chunk['stock_logs'];
            foreach ($chunk['units'] as $productId => $quantity) {
                $unitsByProduct[$productId] += $quantity;
            }
            if ($checkpoint !== null) {
                $checkpoint([
                    'tenant_id' => $tenantId, 'batch' => $batch, 'through_sequence' => $last,
                    'created_this_run' => $created, 'replayed_this_run' => $replayed,
                ]);
            }
        }

        $this->verifyCatalogStock($products, $unitsByProduct, $openingStock);
        $ownedSales = 0;
        for ($first = 1; $first <= $salesTarget; $first += 1_000) {
            $ids = [];
            for ($sequence = $first; $sequence <= min($salesTarget, $first + 999); $sequence++) {
                $ids[] = self::operationId($tenantId, $batch, $sequence);
            }
            $ownedSales += Sale::query()->whereIn('client_operation_id', $ids)->count();
        }
        if ($ownedSales !== $salesTarget) {
            throw new RuntimeException('Synthetic batch sale reconciliation failed.');
        }

        return [
            'tenant_id' => $tenantId, 'batch' => $batch, 'products' => $productCount,
            'sales' => $ownedSales, 'sale_lines' => $lines, 'tracked_sale_movements' => $expectedStockLogs,
            'created_this_run' => $created, 'replayed_this_run' => $replayed,
            'total_amount' => self::money($totalCents),
            'product_ids' => array_keys($products),
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validateProfile(array $input, User $actor): array
    {
        $profile = [
            'version' => $input['version'] ?? null,
            'tenant_id' => $input['tenant_id'] ?? null,
            'batch' => $input['batch'] ?? null,
            'sales' => $input['sales'] ?? 10_000,
            'product_count' => $input['product_count'] ?? 60,
            'history_days' => $input['history_days'] ?? 730,
            'end_date' => $input['end_date'] ?? null,
            'actor_id' => $input['actor_id'] ?? null,
            'tax_basis_points' => $input['tax_basis_points'] ?? null,
        ];
        if (array_diff(array_keys($input), array_keys($profile)) !== []
            || $profile['version'] !== 1
            || ! is_string($profile['tenant_id']) || $profile['tenant_id'] === ''
            || ! tenancy()->initialized || (string) tenant('id') !== $profile['tenant_id']
            || ! is_string($profile['batch'])
            || preg_match('/\A[a-z0-9][a-z0-9-]{0,31}\z/D', $profile['batch']) !== 1
            || ! is_int($profile['sales']) || $profile['sales'] < 1 || $profile['sales'] > 100_000
            || ! is_int($profile['product_count']) || $profile['product_count'] < 12 || $profile['product_count'] > 200
            || ! is_int($profile['history_days']) || $profile['history_days'] < 56 || $profile['history_days'] > 730
            || ! is_string($profile['end_date']) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $profile['end_date']) !== 1
            || ! is_int($profile['actor_id']) || $profile['actor_id'] !== (int) $actor->getKey()
            || ! is_int($profile['tax_basis_points']) || $profile['tax_basis_points'] !== $this->tax->currentBasisPoints()
            || ! $actor->belongsToCurrentTenant() || ! $actor->is_active || $actor->role !== 'shop_admin'
        ) {
            throw new RuntimeException('Synthetic sales profile or tenant context is invalid.');
        }
        try {
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $profile['end_date'], 'Asia/Manila');
        } catch (\Throwable) {
            $end = null;
        }
        if (! $end instanceof CarbonImmutable || $end->toDateString() !== $profile['end_date']
            || $end->gte(CarbonImmutable::now('Asia/Manila')->startOfDay())) {
            throw new RuntimeException('Synthetic sales must end on a complete past Manila day.');
        }

        return $profile;
    }

    /** @param array<string, mixed> $profile @param array<int, int> $openingStock @return array<int, Product> */
    private function catalog(User $actor, array $profile, array $openingStock): array
    {
        return ForecastCache::withoutAutomaticInvalidation(fn (): array => DB::connection('tenant')->transaction(function () use ($actor, $profile, $openingStock): array {
            $prefix = 'SYN-'.strtoupper($profile['batch']).'-';
            $matching = Product::query()->where('sku', 'like', $prefix.'%')->lockForUpdate()->get();
            $existing = $matching->keyBy('sku');
            if ($matching->count() !== $existing->count()
                || ($existing->isNotEmpty() && $existing->count() !== $profile['product_count'])) {
                throw new RuntimeException('Synthetic catalog is incomplete or collides with another batch.');
            }
            $products = [];
            for ($index = 1; $index <= $profile['product_count']; $index++) {
                $spec = $this->productSpec($profile, $index, $openingStock[$index]);
                $product = $existing->get($spec['sku']);
                if ($product !== null) {
                    foreach (['name', 'uom', 'price', 'cost', 'tracks_stock', 'is_active'] as $field) {
                        if ((string) $product->{$field} !== (string) $spec[$field]) {
                            throw new RuntimeException('Synthetic catalog identity changed.');
                        }
                    }
                    if ($product->category_id !== null || (int) $product->warranty_days !== 0) {
                        throw new RuntimeException('Synthetic catalog identity changed.');
                    }
                } else {
                    if ($existing->isNotEmpty()) {
                        throw new RuntimeException('Synthetic catalog is incomplete.');
                    }
                    $product = Product::query()->create($spec);
                    if ($spec['tracks_stock']) {
                        StockLog::query()->create([
                            'product_id' => $product->id, 'action_by' => $actor->id,
                            'old_stock' => 0, 'new_stock' => $openingStock[$index],
                            'qty_changed' => $openingStock[$index], 'action_type' => 'restock',
                            'note' => 'Synthetic evaluation batch '.$profile['batch'].' opening stock',
                        ]);
                    }
                }
                $products[(int) $product->id] = $product;
            }
            if ($existing->isEmpty()) {
                $this->forecastCache->invalidateTenant($profile['tenant_id']);
            }

            return $products;
        }, 3));
    }

    /** @param array<string, mixed> $profile @return array<string, mixed> */
    private function productSpec(array $profile, int $index, int $openingStock): array
    {
        $service = $index > $profile['product_count'] - max(1, intdiv($profile['product_count'], 5));
        $price = 75 + (($index * 37) % 925);

        return [
            'category_id' => null,
            'sku' => 'SYN-'.strtoupper($profile['batch']).'-'.sprintf('%03d', $index)
                .'-'.substr(hash('sha256', json_encode($profile, JSON_THROW_ON_ERROR)), 0, 16),
            'name' => '[SYNTHETIC] '.($service ? 'Print service' : 'Evaluation item').' '.sprintf('%03d', $index),
            'uom' => $service ? 'service' : 'piece',
            'price' => self::money($price * 100), 'cost' => '0.00',
            'stock' => $service ? 0 : $openingStock,
            'tracks_stock' => ! $service, 'low_stock_threshold' => 10,
            'is_active' => true, 'warranty_days' => 0,
        ];
    }

    /** @param array<string, mixed> $profile @param array<int, Product> $products @return array{0:array<string, mixed>,1:array<int, int>} */
    private function salePayload(array $profile, array $products, int $sequence): array
    {
        $ordered = array_values($products);
        $when = $this->occurredAt($profile, $sequence);
        $quantities = [];
        $cart = [];
        $subtotal = 0;
        foreach ($this->quantityPlan($profile, $sequence, $when) as $index => $quantity) {
            $product = $ordered[$index];
            $quantities[(int) $product->id] = $quantity;
            $subtotal += $this->cents((string) $product->price) * $quantity;
            $cart[] = [
                'id' => $product->id, 'quantity' => $quantity,
                'expected_unit_price' => $product->price,
                'expected_identity_version' => ProductSaleIdentity::version($product),
            ];
        }
        $tax = intdiv($subtotal * $profile['tax_basis_points'] + 5_000, 10_000);
        $paid = intdiv($subtotal + $tax + 9_999, 10_000) * 10_000;

        return [[
            'client_operation_id' => self::operationId($profile['tenant_id'], $profile['batch'], $sequence),
            'occurred_at' => $when->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'payment_method' => 'cash',
            'customer_name' => 'Synthetic evaluation '.$profile['batch'].' #'.$sequence,
            'amount_paid' => self::money($paid), 'discount' => '0.00',
            'expected_tax_basis_points' => $profile['tax_basis_points'],
            'cart_items' => $cart,
        ], $quantities];
    }

    /** @param array<string, mixed> $profile @return array<int, int> */
    private function openingStock(array $profile): array
    {
        $units = array_fill(1, $profile['product_count'], 0);
        for ($sequence = 1; $sequence <= $profile['sales']; $sequence++) {
            foreach ($this->quantityPlan($profile, $sequence) as $index => $quantity) {
                $units[$index + 1] += $quantity;
            }
        }
        $serviceStart = $profile['product_count'] - max(1, intdiv($profile['product_count'], 5));
        foreach ($units as $index => &$quantity) {
            $quantity = $index > $serviceStart ? 0 : $quantity + 100 + (($index * 13) % 401);
        }
        unset($quantity);

        return $units;
    }

    /** @param array<string, mixed> $profile @return array<int, int> Zero-based product position to quantity. */
    private function quantityPlan(array $profile, int $sequence, ?CarbonImmutable $when = null): array
    {
        $seed = hexdec(substr(hash('sha256', $profile['batch'].':'.$sequence), 0, 7));
        $lineCount = 1 + ($seed % 4);
        $offset = intdiv($seed, 4) % $profile['product_count'];
        $weekend = ($when ?? $this->occurredAt($profile, $sequence))->isWeekend() ? 1 : 0;
        $plan = [];
        for ($line = 0; $line < $lineCount; $line++) {
            $plan[($offset + $line) % $profile['product_count']] = 1 + (($seed >> ($line * 3)) % 3) + $weekend;
        }

        return $plan;
    }

    /** @param array<string, mixed> $profile */
    private function occurredAt(array $profile, int $sequence): CarbonImmutable
    {
        $day = ($sequence - 1) % $profile['history_days'];

        return CarbonImmutable::parse($profile['end_date'], 'Asia/Manila')
            ->subDays($profile['history_days'] - 1 - $day)
            ->setTime(9 + ($sequence % 9), ($sequence * 7) % 60);
    }

    /** @param array<int, Product> $products @param array<int, int> $unitsByProduct @param array<int, int> $openingStock */
    private function verifyCatalogStock(array $products, array $unitsByProduct, array $openingStock): void
    {
        foreach (array_values($products) as $index => $product) {
            $id = (int) $product->id;
            $expected = $product->tracks_stock ? $openingStock[$index + 1] - $unitsByProduct[$id] : 0;
            if ((int) $product->fresh()->stock !== $expected) {
                throw new RuntimeException('Synthetic product stock reconciliation failed.');
            }
        }
    }

    /** Refuse user/test transactions on this catalog before adding another chunk. */
    private function verifyExistingSales(array $profile, array $products, array $openingStock): void
    {
        $ids = [];
        for ($sequence = 1; $sequence <= $profile['sales']; $sequence++) {
            $ids[self::operationId($profile['tenant_id'], $profile['batch'], $sequence)] = true;
        }
        $units = array_fill_keys(array_keys($products), 0);
        $movements = array_fill_keys(array_keys($products), 0);
        SaleItem::query()->whereIn('product_id', array_keys($products))
            ->with('sale:id,client_operation_id')
            ->chunkById(1_000, function ($items) use (&$units, &$movements, $ids, $products): void {
                foreach ($items as $item) {
                    if (! isset($ids[(string) $item->sale?->client_operation_id])) {
                        throw new RuntimeException('Synthetic catalog was used by a sale outside this batch.');
                    }
                    $id = (int) $item->product_id;
                    $units[$id] += (int) $item->quantity;
                    if ($products[$id]->tracks_stock) {
                        $movements[$id]++;
                    }
                }
            });
        foreach (array_values($products) as $index => $product) {
            $id = (int) $product->id;
            $expected = $product->tracks_stock ? $openingStock[$index + 1] - $units[$id] : 0;
            if ((int) $product->stock !== $expected) {
                throw new RuntimeException('Synthetic catalog stock changed outside this batch.');
            }
            $logs = StockLog::query()->where('product_id', $id);
            if ($logs->count() !== ($product->tracks_stock ? 1 + $movements[$id] : 0)
                || $logs->whereNotIn('action_type', ['sale', 'restock'])->exists()) {
                throw new RuntimeException('Synthetic catalog stock ledger changed outside this batch.');
            }
            if ($product->tracks_stock) {
                $opening = StockLog::query()->where('product_id', $id)->where('action_type', 'restock')->get();
                if ($opening->count() !== 1
                    || (int) $opening->first()->old_stock !== 0
                    || (int) $opening->first()->new_stock !== $openingStock[$index + 1]
                    || (int) $opening->first()->qty_changed !== $openingStock[$index + 1]
                    || (string) $opening->first()->note !== 'Synthetic evaluation batch '.$profile['batch'].' opening stock'
                    || (int) StockLog::query()->where('product_id', $id)->where('action_type', 'sale')->sum('qty_changed') !== -$units[$id]) {
                    throw new RuntimeException('Synthetic catalog opening stock or sale movements changed.');
                }
            }
        }
    }

    private function cents(string $value): int
    {
        if (preg_match('/\A([0-9]+)\.([0-9]{2})\z/D', $value, $match) !== 1) {
            throw new RuntimeException('Synthetic money value is invalid.');
        }

        return ((int) $match[1] * 100) + (int) $match[2];
    }

    private static function money(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    private static function operationId(string $tenantId, string $batch, int $sequence): string
    {
        $hex = substr(hash('sha256', $tenantId."\0".$batch."\0".$sequence), 0, 32);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 3) | 8);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }
}

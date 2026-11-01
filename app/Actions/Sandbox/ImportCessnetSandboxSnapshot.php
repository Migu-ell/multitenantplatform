<?php

declare(strict_types=1);

namespace App\Actions\Sandbox;

use App\Models\Category;
use App\Models\HistoricalImportBatch;
use App\Models\HistoricalImportRecord;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use App\Services\Imports\TenantInventoryImportLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** An isolated local snapshot: source stock is opening stock; old sales do not move it. */
final class ImportCessnetSandboxSnapshot
{
    public const FORMAT = 'cessnet_sandbox_sqlite';

    public const SOURCE_SYSTEM = 'cessnet_local_sqlite_2026_10_05';

    public function __construct(private readonly TenantInventoryImportLock $lock) {}

    /** @return array{batch_id: string, products: int, sales: int, lines: int, replay: bool} */
    public function execute(array $snapshot, User $actor, string $expectedTenantId): array
    {
        $this->assertTenant($expectedTenantId);
        $this->validateSnapshot($snapshot);

        return $this->lock->run(function () use ($snapshot, $actor, $expectedTenantId): array {
            $this->assertTenant($expectedTenantId);

            return DB::connection('tenant')->transaction(function () use ($snapshot, $actor, $expectedTenantId): array {
                $this->assertTenant($expectedTenantId);
                $admin = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
                if ($admin === null || ! $admin->is_active || $admin->role !== 'shop_admin'
                    || ! $admin->belongsToCurrentTenant() || ! $actor->belongsToCurrentTenant()) {
                    throw new RuntimeException('An active administrator of the target tenant is required.');
                }

                $prior = HistoricalImportBatch::query()
                    ->where('kind', 'sales')->where('format', self::FORMAT)
                    ->where('source_system', self::SOURCE_SYSTEM)
                    ->where('source_sha256', $snapshot['source_sha256'])
                    ->lockForUpdate()->first();
                if ($prior !== null) {
                    if ($prior->status !== 'completed') {
                        throw new RuntimeException('An incomplete sandbox snapshot batch already exists.');
                    }

                    return [
                        'batch_id' => (string) $prior->id,
                        'products' => (int) ($prior->preview['catalog_count'] ?? 0),
                        'sales' => (int) $prior->created_count,
                        'lines' => (int) ($prior->preview['line_count'] ?? 0),
                        'replay' => true,
                    ];
                }

                $this->assertEmptyBusinessData();
                $now = now();
                $batch = HistoricalImportBatch::query()->create([
                    'actor_id' => $admin->id, 'kind' => 'sales', 'format' => self::FORMAT,
                    'source_system' => self::SOURCE_SYSTEM, 'timezone' => 'Asia/Manila',
                    'status' => 'importing', 'include_inventory' => true,
                    'source_sha256' => $snapshot['source_sha256'],
                ]);
                $batch->forceFill([
                    'confirmer_id' => $admin->id, 'confirmed_at' => $now,
                    'source_rows' => count($snapshot['sales']) + $this->lineCount($snapshot),
                    'record_count' => count($snapshot['sales']),
                    'preview' => [
                        'sandbox_only' => true,
                        'quantity_mapping_unreviewed' => true,
                        'catalog_count' => count($snapshot['products']),
                        'sale_count' => count($snapshot['sales']),
                        'line_count' => $this->lineCount($snapshot),
                        'source_cutoff' => $snapshot['source_cutoff'] ?? null,
                        'stock_basis' => 'source_catalog_snapshot',
                    ],
                ])->save();

                $categoryIds = [];
                $productIds = [];
                foreach ($snapshot['products'] as $row) {
                    $category = trim((string) ($row['category'] ?? ''));
                    if ($category !== '' && ! isset($categoryIds[$category])) {
                        $categoryIds[$category] = Category::query()->create(['name' => $category])->id;
                    }
                    $product = Product::query()->create([
                        'category_id' => $categoryIds[$category] ?? null,
                        'sku' => $row['sku'], 'name' => $row['name'],
                        'price' => $row['price'], 'cost' => $row['cost'] ?? '0.00',
                        'stock' => $this->wholeNumber($row['stock'], 'product stock'),
                        'low_stock_threshold' => $this->threshold($row['low_stock_threshold'] ?? null),
                        'uom' => $row['uom'] ?? null, 'alt_uom' => $row['alt_uom'] ?? null,
                        'alt_factor' => $row['alt_factor'] ?? '1.00',
                        'alt_price' => $row['alt_price'] ?? null,
                        'is_active' => true,
                        'warranty_days' => 0,
                    ]);
                    $productIds[(string) $row['source_id']] = (int) $product->id;
                    if ((int) $product->stock !== 0) {
                        StockLog::query()->create([
                            'product_id' => $product->id, 'action_by' => $admin->id,
                            'old_stock' => 0, 'new_stock' => $product->stock,
                            'qty_changed' => $product->stock,
                            'action_type' => 'sandbox_opening_snapshot',
                            'note' => 'Local CESSNET October 5 catalog stock snapshot; source stock logs were not replayed.',
                        ]);
                    }
                }

                foreach ($snapshot['sales'] as $record) {
                    $occurredAt = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $record['sold_at'], 'Asia/Manila');
                    if ($occurredAt === false || $occurredAt->format('Y-m-d H:i:s') !== $record['sold_at']) {
                        throw new RuntimeException('A source sale date is invalid.');
                    }
                    $sale = Sale::query()->create([
                        'cashier_id' => $admin->id,
                        'subtotal' => $record['subtotal'],
                        'discount_amount' => $record['discount'],
                        'labor_amount' => $record['labor'],
                        'vat_amount' => $record['tax'],
                        'total_amount' => $record['total'],
                        'amount_paid' => $record['paid'],
                        'change_amount' => $record['change'],
                        'payment_method' => $record['payment_method'],
                        'occurred_at' => $occurredAt->utc(),
                    ]);
                    $sourceLines = [];
                    foreach ($record['lines'] as $line) {
                        $sourceProductId = $line['source_product_id'] ?? null;
                        $linkedProductId = $sourceProductId === null ? null : ($productIds[(string) $sourceProductId] ?? null);
                        SaleItem::query()->create([
                            'sale_id' => $sale->id,
                            'product_id' => $linkedProductId,
                            'name' => $line['name'], 'uom' => $line['uom'] ?? null,
                            'quantity' => $this->wholeNumber($line['quantity'], 'sale quantity'),
                            'unit_price' => $line['unit_price'], 'line_total' => $line['line_total'],
                            'warranty_days' => null,
                        ]);
                        $sourceLines[] = [
                            'source_id' => (string) $line['source_id'],
                            'source_product_id' => $sourceProductId,
                            'linked_product_id' => $linkedProductId,
                            'name' => $line['name'], 'uom' => $line['uom'] ?? null,
                            'quantity' => (string) $line['quantity'],
                            'unit_price' => $line['unit_price'], 'line_total' => $line['line_total'],
                        ];
                    }
                    HistoricalImportRecord::query()->create([
                        'batch_id' => $batch->id, 'kind' => 'sales',
                        'source_system' => self::SOURCE_SYSTEM,
                        'source_id' => (string) $record['source_id'],
                        'payload_sha256' => hash('sha256', json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
                        'target_id' => $sale->id,
                        'metadata' => [
                            'source_sold_at' => $record['sold_at'],
                            'source_created_at' => $record['source_created_at'] ?? null,
                            'source_quotation_id' => $record['source_quotation_id'] ?? null,
                            'source_cashier_name' => $record['source_cashier_name'] ?? null,
                            'source_header' => [
                                'subtotal' => $record['subtotal'], 'discount' => $record['discount'],
                                'labor' => $record['labor'], 'tax' => $record['tax'],
                                'total' => $record['total'], 'paid' => $record['paid'],
                                'change' => $record['change'], 'payment_method' => $record['payment_method'],
                            ],
                            'source_lines' => $sourceLines,
                        ],
                    ]);
                }

                $batch->forceFill([
                    'status' => 'completed', 'created_count' => count($snapshot['sales']),
                    'completed_at' => now(), 'version' => 1,
                ])->save();

                return [
                    'batch_id' => (string) $batch->id,
                    'products' => count($snapshot['products']),
                    'sales' => count($snapshot['sales']),
                    'lines' => $this->lineCount($snapshot),
                    'replay' => false,
                ];
            }, 3);
        });
    }

    private function assertTenant(string $expectedTenantId): void
    {
        if (! tenancy()->initialized || tenant() === null
            || ! hash_equals($expectedTenantId, (string) tenant()->getTenantKey())) {
            throw new RuntimeException('The sandbox target tenant is not initialized.');
        }
    }

    private function assertEmptyBusinessData(): void
    {
        foreach ([
            'categories', 'products', 'sales', 'sale_items', 'stock_logs', 'customers',
            'quotations', 'quotation_items', 'repair_jobs', 'rma_claims',
            'inventory_import_batches',
            'historical_import_batches', 'historical_import_records',
        ] as $table) {
            if (DB::connection('tenant')->table($table)->exists()) {
                throw new RuntimeException('The sandbox target already contains business data.');
            }
        }

        $archiveHeaders = Schema::connection('tenant')->hasTable('historical_sales');
        $archiveLines = Schema::connection('tenant')->hasTable('historical_sale_items');
        if ($archiveHeaders !== $archiveLines) {
            throw new RuntimeException('The sandbox target has a partial archive schema.');
        }

        foreach (['repair_items', 'legacy_product_mappings', 'historical_sales', 'historical_sale_items'] as $table) {
            if (Schema::connection('tenant')->hasTable($table)
                && DB::connection('tenant')->table($table)->exists()) {
                throw new RuntimeException('The sandbox target already contains business data.');
            }
        }
    }

    private function validateSnapshot(array $snapshot): void
    {
        if (! preg_match('/^[a-f0-9]{64}$/', (string) ($snapshot['source_sha256'] ?? ''))
            || ! is_array($snapshot['products'] ?? null) || ! is_array($snapshot['sales'] ?? null)
            || $snapshot['products'] === [] || $snapshot['sales'] === []) {
            throw new RuntimeException('The sandbox snapshot is incomplete.');
        }
        $ids = [];
        $skus = [];
        foreach ($snapshot['products'] as $row) {
            $id = (string) ($row['source_id'] ?? '');
            $sku = trim((string) ($row['sku'] ?? ''));
            if ($id === '' || isset($ids[$id]) || $sku === '' || trim((string) ($row['name'] ?? '')) === '') {
                throw new RuntimeException('The source catalog has missing or duplicate identities.');
            }
            $skuKey = mb_strtolower($sku);
            if (isset($skus[$skuKey])) {
                throw new RuntimeException('The source catalog has duplicate SKUs.');
            }
            $ids[$id] = true;
            $skus[$skuKey] = true;
            $this->wholeNumber($row['stock'] ?? null, 'product stock');
            $this->threshold($row['low_stock_threshold'] ?? null);
            $this->money($row['price'] ?? null, 'product price');
            $this->money($row['cost'] ?? '0.00', 'product cost');
        }
        $saleIds = [];
        $lineIds = [];
        foreach ($snapshot['sales'] as $record) {
            $id = (string) ($record['source_id'] ?? '');
            if ($id === '' || isset($saleIds[$id]) || ! is_array($record['lines'] ?? null) || $record['lines'] === []) {
                throw new RuntimeException('The source sales have missing, duplicate or empty receipts.');
            }
            $saleIds[$id] = true;
            foreach (['subtotal', 'discount', 'labor', 'tax', 'total', 'paid', 'change'] as $field) {
                $this->money($record[$field] ?? null, "sale {$field}");
            }
            if (! in_array($record['payment_method'] ?? null, ['cash', 'gcash', 'card'], true)) {
                throw new RuntimeException('The source payment method is invalid.');
            }
            if (! is_string($record['sold_at'] ?? null)
                || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $record['sold_at'])) {
                throw new RuntimeException('A source sale date is missing or invalid.');
            }
            foreach ($record['lines'] as $line) {
                $lineId = (string) ($line['source_id'] ?? '');
                if ($lineId === '' || isset($lineIds[$lineId]) || trim((string) ($line['name'] ?? '')) === '') {
                    throw new RuntimeException('The source lines have missing or duplicate identities.');
                }
                $lineIds[$lineId] = true;
                $this->wholeNumber($line['quantity'] ?? null, 'sale quantity');
                $this->money($line['unit_price'] ?? null, 'line unit price');
                $this->money($line['line_total'] ?? null, 'line total');
            }
        }
    }

    private function wholeNumber(mixed $value, string $field): int
    {
        if (! is_int($value) && ! is_string($value)) {
            throw new RuntimeException("Invalid {$field}.");
        }
        $text = (string) $value;
        if (! preg_match('/^-?\d+(?:\.0+)?$/', $text)) {
            throw new RuntimeException("Invalid {$field}.");
        }
        $number = (int) $text;
        if ((string) $number !== preg_replace('/\.0+$/', '', $text)
            || $number < -2147483648 || $number > 2147483647) {
            throw new RuntimeException("Invalid {$field}.");
        }

        return $number;
    }

    private function money(mixed $value, string $field): void
    {
        if (! is_string($value) || ! preg_match('/^-?\d+(?:\.\d{1,2})?$/', $value)) {
            throw new RuntimeException("Invalid {$field}.");
        }
    }

    private function threshold(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 10;
        }
        $threshold = $this->wholeNumber($value, 'low stock threshold');
        if ($threshold < 0) {
            throw new RuntimeException('Invalid low stock threshold.');
        }

        return $threshold;
    }

    private function lineCount(array $snapshot): int
    {
        return array_sum(array_map(static fn (array $sale): int => count($sale['lines']), $snapshot['sales']));
    }
}

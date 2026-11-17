<?php

declare(strict_types=1);

namespace App\Actions\HistoricalImports;

use App\Actions\Inventory\DeliveryLedger;
use App\Models\Category;
use App\Models\Customer;
use App\Models\HistoricalImportBatch;
use App\Models\HistoricalImportRecord;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use App\Services\Forecasting\ForecastCache;
use App\Services\HistoricalImports\PrivateHistoricalImportStorage;
use App\Services\Imports\TenantInventoryImportLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

final class CommitHistoricalImportAction
{
    public function __construct(
        private readonly PrivateHistoricalImportStorage $storage,
        private readonly TenantInventoryImportLock $lock,
    ) {}

    public function execute(string $batchId, ?string $dispatchToken = null): HistoricalImportBatch
    {
        if (! tenancy()->initialized || tenant() === null) {
            throw new RuntimeException('Tenant context is unavailable.');
        }

        return $this->lock->run(function () use ($batchId, $dispatchToken): HistoricalImportBatch {
            $batch = HistoricalImportBatch::query()->findOrFail($batchId);
            if ($batch->status === 'completed') {
                return $batch;
            }
            if ($batch->kind === 'repairs' && ! tenant()->fresh()->allowsRepairs()) {
                throw new RuntimeException('Repair history is not available on this plan.');
            }
            if (! in_array($batch->status, ['ready', 'queued'], true)
                || ($dispatchToken === null && $batch->status !== 'ready')
                || ($dispatchToken !== null && ($batch->status !== 'queued' || ! hash_equals((string) $batch->dispatch_token, $dispatchToken)))
                || $batch->expires_at?->isPast()
                || $batch->confirmer_id === null || $batch->confirmed_at === null
                || (int) ($batch->preview['error_count'] ?? 1) !== 0) {
                throw new RuntimeException('The historical import is stale or cannot be committed.');
            }
            $this->storage->verified((string) $batch->source_path, (string) $batch->source_sha256);
            $json = $this->storage->verified((string) $batch->staged_path, (string) $batch->staged_sha256);
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($data) || ! is_array($data['records'] ?? null) || ! is_array($data['products'] ?? null)
                || count($data['records']) !== (int) $batch->record_count
                || count($data['records']) > (int) config('imports.history.max_records', 15_000)) {
                throw new RuntimeException('The historical import stage is invalid.');
            }

            return ForecastCache::withoutAutomaticInvalidation(fn () => DB::connection('tenant')->transaction(function () use ($batchId, $dispatchToken, $data): HistoricalImportBatch {
                $batch = HistoricalImportBatch::query()->whereKey($batchId)->lockForUpdate()->firstOrFail();
                if ($batch->kind === 'repairs' && ! tenant()->fresh()->allowsRepairs()) {
                    throw new RuntimeException('Repair history is not available on this plan.');
                }
                if (! in_array($batch->status, ['ready', 'queued'], true)
                    || ($dispatchToken === null && $batch->status !== 'ready')
                    || ($dispatchToken !== null && ($batch->status !== 'queued' || ! hash_equals((string) $batch->dispatch_token, $dispatchToken)))
                    || $batch->expires_at?->isPast()) {
                    throw new RuntimeException('The historical import changed.');
                }
                $actor = User::query()->whereKey($batch->confirmer_id)->lockForUpdate()->first();
                if ($actor === null || ! $actor->is_active || ! Gate::forUser($actor)->allows('update', $batch)) {
                    throw new RuntimeException('The confirming administrator is no longer authorized.');
                }
                $batch->forceFill(['status' => 'importing'])->save();
                $products = Product::query()->whereNotNull('sku')->lockForUpdate()->get()->keyBy(
                    static fn (Product $product): string => mb_strtolower(trim((string) $product->sku)),
                );
                if ($batch->kind === 'sales' && $batch->include_inventory) {
                    foreach ($data['products'] as $row) {
                        $sku = trim((string) ($row['sku'] ?? ''));
                        if ($sku === '') {
                            throw new RuntimeException('A source product has no SKU.');
                        }
                        $key = mb_strtolower($sku);
                        if ($products->has($key)) {
                            continue;
                        }
                        $category = trim((string) ($row['category'] ?? ''));
                        $categoryId = $category === '' ? null : Category::query()->firstOrCreate(['name' => $category])->getKey();
                        $product = Product::query()->create([
                            'category_id' => $categoryId, 'sku' => $sku, 'name' => $row['name'],
                            'price' => $row['price'], 'cost' => $row['cost'],
                            'stock' => $row['openingStock'], 'low_stock_threshold' => $row['lowStockThreshold'],
                            'uom' => $row['uom'], 'alt_uom' => $row['altUom'],
                            'alt_factor' => $row['altFactor'], 'alt_price' => $row['altPrice'],
                            'is_active' => true,
                        ]);
                        $products->put($key, $product);
                        if ((int) $row['openingStock'] > 0) {
                            $log = StockLog::query()->create([
                                'product_id' => $product->getKey(), 'action_by' => $actor->getKey(),
                                'old_stock' => 0, 'new_stock' => $row['openingStock'],
                                'qty_changed' => $row['openingStock'], 'action_type' => 'inventory_import',
                                'note' => 'Opening stock from historical catalog import.',
                            ]);
                            app(DeliveryLedger::class)->receive($product, $log, [], 'historical_import');
                        }
                    }
                }
                $existing = HistoricalImportRecord::query()->where('kind', $batch->kind)
                    ->where('source_system', $batch->source_system)
                    ->whereIn('source_id', array_column($data['records'], 'source_id'))
                    ->lockForUpdate()->get()->keyBy('source_id');
                $technicians = $batch->kind === 'repairs'
                    ? User::query()->where('role', 'technician')->where('is_active', true)->lockForUpdate()->get()->keyBy(
                        static fn (User $user): string => mb_strtolower(trim((string) $user->email)),
                    ) : collect();
                $customerEmails = collect($data['records'])->pluck('customer_email')->filter()
                    ->map(static fn (string $email): string => mb_strtolower(trim($email)))->unique()->values()->all();
                $customers = $batch->kind === 'repairs' && $customerEmails !== []
                    ? Customer::query()->whereIn('email', $customerEmails)->get()->groupBy(
                        static fn (Customer $customer): string => mb_strtolower(trim((string) $customer->email)),
                    ) : collect();
                $created = 0;
                $skipped = 0;
                foreach ($data['records'] as $record) {
                    $sourceId = (string) ($record['source_id'] ?? '');
                    if ($sourceId === '') {
                        throw new RuntimeException('A source record has no identity.');
                    }
                    $hash = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                    if ($prior = $existing->get($sourceId)) {
                        if (! hash_equals($prior->payload_sha256, $hash)) {
                            throw new RuntimeException('A historical source record conflicts with an earlier import.');
                        }
                        $skipped++;

                        continue;
                    }
                    $target = $batch->kind === 'sales'
                        ? $this->sale($record, $products, $actor)
                        : $this->repair($record, $technicians, $customers);
                    HistoricalImportRecord::query()->create([
                        'batch_id' => $batch->id, 'kind' => $batch->kind,
                        'source_system' => $batch->source_system, 'source_id' => $sourceId,
                        'payload_sha256' => $hash, 'target_id' => $target,
                        'metadata' => $batch->kind === 'sales' ? ['source_cashier_name' => $record['cashier_name'] ?? null] : null,
                    ]);
                    $created++;
                }
                $batch->forceFill([
                    'status' => 'completed', 'created_count' => $created, 'skipped_count' => $skipped,
                    'completed_at' => now(), 'safe_failure_code' => null, 'version' => (int) $batch->version + 1,
                ])->save();

                if ($created > 0 || $batch->include_inventory) {
                    app(ForecastCache::class)->invalidateTenant((string) tenant('id'));
                }

                return $batch->fresh();
            }, 3));
        });
    }

    private function sale(array $record, $products, User $actor): int
    {
        $sale = Sale::query()->create([
            'cashier_id' => $actor->getKey(), 'subtotal' => $record['subtotal'],
            'discount_amount' => $record['discount'], 'labor_amount' => $record['labor'],
            'vat_amount' => $record['tax'], 'total_amount' => $record['total'],
            'amount_paid' => $record['paid'], 'change_amount' => $record['change'],
            'payment_method' => $record['payment_method'], 'occurred_at' => $record['sold_at'],
        ]);
        foreach ($record['lines'] as $line) {
            $product = $products->get(mb_strtolower(trim((string) $line['sku'])));
            if ($product === null) {
                throw new RuntimeException('A historical sale refers to a missing product.');
            }
            SaleItem::query()->create([
                'sale_id' => $sale->id, 'product_id' => $product->id,
                'name' => $line['name'] ?: $product->name, 'uom' => $line['uom'] ?: $product->uom,
                'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'],
                'line_total' => $line['line_total'],
            ]);
        }

        return (int) $sale->id;
    }

    private function repair(array $record, $technicians, $customers): int
    {
        $technician = $technicians->get(mb_strtolower(trim((string) $record['technician_email'])));
        $customerEmail = mb_strtolower(trim((string) ($record['customer_email'] ?? '')));
        $matchingCustomers = $customerEmail === '' ? null : $customers->get($customerEmail);
        if ($technician === null || ($customerEmail !== '' && $matchingCustomers?->count() !== 1)) {
            throw new RuntimeException('A historical repair refers to an unavailable shop identity.');
        }
        $customer = $matchingCustomers?->first();
        $job = new RepairJob([
            'technician_id' => $technician->id, 'customer_id' => $customer?->id,
            'device' => $record['device'], 'issue_description' => $record['issue_description'],
            'status' => $record['status'], 'estimated_cost' => $record['estimated_cost'],
            'final_cost' => $record['final_cost'], 'technician_notes' => $record['technician_notes'],
            'completed_at' => $record['completed_at'],
        ]);
        $job->timestamps = false;
        $job->forceFill(['created_at' => $record['created_at'], 'updated_at' => $record['created_at']]);
        $job->save();

        return (int) $job->id;
    }
}

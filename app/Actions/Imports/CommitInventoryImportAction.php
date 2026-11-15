<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Inventory\DeliveryLedger;
use App\Enums\InventoryImportBatchStatus;
use App\Enums\InventoryImportDuplicateStrategy;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Models\Category;
use App\Models\InventoryImportBatch;
use App\Models\Product;
use App\Models\StockLog;
use App\Models\User;
use App\Services\Forecasting\ForecastCache;
use App\Services\Imports\InventoryImportDatasetCodec;
use App\Services\Imports\InventoryImportReportWriter;
use App\Services\Imports\PrivateInventoryImportStorage;
use App\Services\Imports\TenantInventoryImportLock;
use App\ValueObjects\Imports\CanonicalInventoryProduct;
use App\ValueObjects\Imports\InventoryImportDataset;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class CommitInventoryImportAction
{
    private const PROCESSING_LEASE_SECONDS = 420;

    public function __construct(
        private readonly InventoryImportDatasetCodec $codec,
        private readonly PrivateInventoryImportStorage $storage,
        private readonly InventoryImportReportWriter $reports,
        private readonly TenantInventoryImportLock $lock,
    ) {}

    public function execute(
        string $batchId,
        ?string $attemptToken = null,
        ?string $dispatchToken = null,
        ?int $attemptVersion = null,
        ?InventoryImportDuplicateStrategy $claimedStrategy = null,
    ): InventoryImportBatch {
        $this->assertContextAndId($batchId);
        $this->assertDispatchClaim($attemptToken, $dispatchToken, $attemptVersion, $claimedStrategy);

        return $this->lock->run(function () use (
            $batchId,
            $attemptToken,
            $dispatchToken,
            $attemptVersion,
            $claimedStrategy,
        ): InventoryImportBatch {
            $acknowledgement = $this->acknowledgeDispatch(
                $batchId,
                $attemptToken,
                $dispatchToken,
                $attemptVersion,
                $claimedStrategy,
            );
            $batch = $acknowledgement['batch'];
            if (! $acknowledgement['current']) {
                return $batch;
            }

            if ($batch->status === InventoryImportBatchStatus::Completed) {
                $this->ensureCompletedReport($batch);

                return $batch->fresh();
            }

            if ($batch->expires_at !== null && $batch->expires_at->isPast()) {
                $this->expire($batch);
                throw InventoryImportWorkflowException::for('batch_expired');
            }

            if ($batch->status !== InventoryImportBatchStatus::Ready) {
                throw InventoryImportWorkflowException::for('invalid_state');
            }

            try {
                $dataset = $this->verifiedDataset($batch);
            } catch (InventoryImportWorkflowException $exception) {
                $this->markTerminalFailure(
                    $batchId,
                    $exception->safeCode,
                    $attemptToken,
                    $dispatchToken,
                    $attemptVersion,
                    $claimedStrategy,
                );
                throw $exception;
            }

            try {
                $completed = ForecastCache::withoutAutomaticInvalidation(fn () => DB::connection('tenant')->transaction(
                    fn (): InventoryImportBatch => $this->commitTransaction(
                        $batchId,
                        $dataset->products,
                        $attemptToken,
                        $dispatchToken,
                        $attemptVersion,
                        $claimedStrategy,
                    ),
                    3,
                ));
            } catch (InventoryImportWorkflowException $exception) {
                $this->markTerminalFailure(
                    $batchId,
                    $exception->safeCode,
                    $attemptToken,
                    $dispatchToken,
                    $attemptVersion,
                    $claimedStrategy,
                );
                throw $exception;
            } catch (Throwable $exception) {
                Log::error('Inventory import commit failed.', [
                    'tenant_id' => (string) tenant()->getTenantKey(),
                    'batch_id' => $batchId,
                    'error_code' => 'import_failed',
                    'exception_type' => $exception::class,
                ]);

                throw InventoryImportWorkflowException::for('import_failed');
            }

            if ($completed->status !== InventoryImportBatchStatus::Completed) {
                return $completed->fresh();
            }

            $this->ensureCompletedReport($completed);

            return $completed->fresh();
        });
    }

    public function markTerminalFailure(
        string $batchId,
        string $safeCode = 'import_failed',
        ?string $attemptToken = null,
        ?string $dispatchToken = null,
        ?int $attemptVersion = null,
        ?InventoryImportDuplicateStrategy $claimedStrategy = null,
    ): void {
        if (! tenancy()->initialized || ! Str::isUuid($batchId)) {
            return;
        }
        $this->assertDispatchClaim($attemptToken, $dispatchToken, $attemptVersion, $claimedStrategy);

        $failed = DB::connection('tenant')->transaction(function () use (
            $batchId,
            $safeCode,
            $attemptToken,
            $dispatchToken,
            $attemptVersion,
            $claimedStrategy,
        ): ?InventoryImportBatch {
            $batch = InventoryImportBatch::query()->whereKey($batchId)->lockForUpdate()->first();
            if ($batch === null
                || $batch->isTerminal()
                || ! in_array($batch->status, [
                    InventoryImportBatchStatus::Ready,
                    InventoryImportBatchStatus::Importing,
                ], true)
                || ! $this->matchesDispatchClaim(
                    $batch,
                    $attemptToken,
                    $dispatchToken,
                    $attemptVersion,
                    $claimedStrategy,
                )
            ) {
                return null;
            }

            $batch->forceFill([
                'status' => InventoryImportBatchStatus::Failed,
                'safe_failure_code' => $safeCode,
                'failed_at' => now(),
                'created_rows' => 0,
                'updated_rows' => 0,
                'skipped_rows' => 0,
                'dispatch_state' => $attemptToken === null ? $batch->dispatch_state : 'failed',
                'dispatch_lease_expires_at' => null,
                'version' => (int) $batch->version + 1,
            ])->save();

            return $batch->fresh();
        }, 3);

        if ($failed === null) {
            return;
        }

        try {
            $this->reports->write($failed, InventoryImportBatchStatus::Failed, [
                'total_rows' => (int) $failed->total_rows,
                'valid_rows' => (int) $failed->valid_rows,
                'invalid_rows' => (int) $failed->invalid_rows,
                'created_rows' => 0,
                'updated_rows' => 0,
                'skipped_rows' => 0,
            ], $safeCode);
        } catch (Throwable) {
            // The terminal state is already durable when report storage is unavailable.
        }
    }

    /** @param list<CanonicalInventoryProduct> $products */
    private function commitTransaction(
        string $batchId,
        array $products,
        ?string $attemptToken,
        ?string $dispatchToken,
        ?int $attemptVersion,
        ?InventoryImportDuplicateStrategy $claimedStrategy,
    ): InventoryImportBatch {
        $batch = InventoryImportBatch::query()->whereKey($batchId)->lockForUpdate()->first();
        if ($batch === null) {
            throw InventoryImportWorkflowException::for('batch_not_found');
        }
        if ($batch->status === InventoryImportBatchStatus::Completed) {
            return $batch;
        }
        if (! $this->matchesDispatchClaim(
            $batch,
            $attemptToken,
            $dispatchToken,
            $attemptVersion,
            $claimedStrategy,
        )) {
            return $batch;
        }
        if ($batch->status !== InventoryImportBatchStatus::Ready) {
            throw InventoryImportWorkflowException::for('invalid_state');
        }
        if ($batch->expires_at !== null && $batch->expires_at->isPast()) {
            throw InventoryImportWorkflowException::for('batch_expired');
        }

        if ($batch->confirmed_at === null || $batch->confirmer_id === null) {
            throw InventoryImportWorkflowException::for('approval_missing');
        }

        $actor = $batch->confirmer_id === null
            ? null
            : User::query()->whereKey($batch->confirmer_id)->lockForUpdate()->first();
        if ($actor === null || ! $actor->is_active || ! Gate::forUser($actor)->allows('update', $batch)) {
            throw InventoryImportWorkflowException::for('import_failed');
        }

        $batch->transitionTo(InventoryImportBatchStatus::Importing, [
            'import_started_at' => now(),
            'safe_failure_code' => null,
        ]);

        $existingProducts = $this->existingProducts($products);
        if ($batch->duplicate_strategy === InventoryImportDuplicateStrategy::Fail
            && $existingProducts->isNotEmpty()
        ) {
            throw InventoryImportWorkflowException::for('duplicate_sku');
        }

        $categories = $this->categories($products);
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($products as $row) {
            $normalizedSku = $row->sku === null ? null : $this->normalize($row->sku);
            if ($normalizedSku === null) {
                throw InventoryImportWorkflowException::for('staged_invalid');
            }

            /** @var Product|null $existing */
            $existing = $existingProducts->get($normalizedSku);
            if ($existing !== null) {
                if ($batch->duplicate_strategy === InventoryImportDuplicateStrategy::Skip) {
                    $skipped++;

                    continue;
                }

                if ($batch->duplicate_strategy !== InventoryImportDuplicateStrategy::Update) {
                    throw InventoryImportWorkflowException::for('duplicate_sku');
                }

                if ($existing->is_draft) {
                    throw InventoryImportWorkflowException::for('draft_product');
                }

                $attributes = $this->catalogAttributes($row, $categories);
                if (is_array($batch->mapping) && $batch->mapping !== []) {
                    foreach (['cost', 'alt_uom', 'alt_factor', 'alt_price'] as $field) {
                        if (! array_key_exists($field, $batch->mapping)) {
                            unset($attributes[$field]);
                        }
                    }
                }
                $existing->update($attributes);
                $updated++;

                continue;
            }

            $product = Product::query()->create([
                ...$this->catalogAttributes($row, $categories),
                'sku' => $row->sku,
                'stock' => $row->openingStock,
                'is_active' => true,
            ]);
            $created++;

            if ($row->openingStock > 0) {
                $log = StockLog::query()->create([
                    'product_id' => $product->getKey(),
                    'action_by' => $batch->confirmer_id,
                    'inventory_import_batch_id' => $batch->getKey(),
                    'old_stock' => 0,
                    'new_stock' => $row->openingStock,
                    'qty_changed' => $row->openingStock,
                    'action_type' => 'inventory_import',
                    'note' => 'Opening stock from verified inventory import.',
                ]);
                app(DeliveryLedger::class)->receive($product, $log, [], 'inventory_import');
            }
        }

        $batch->transitionTo(InventoryImportBatchStatus::Completed, [
            'created_rows' => $created,
            'updated_rows' => $updated,
            'skipped_rows' => $skipped,
            'completed_at' => now(),
            'safe_failure_code' => null,
            'dispatch_state' => $attemptToken === null ? $batch->dispatch_state : 'completed',
            'dispatch_lease_expires_at' => null,
        ]);

        if ($created > 0 || $updated > 0) {
            app(ForecastCache::class)->invalidateTenant((string) tenant('id'));
        }

        return $batch;
    }

    /** @param list<CanonicalInventoryProduct> $products @return Collection<string, Product> */
    private function existingProducts(array $products): Collection
    {
        $skus = collect($products)
            ->pluck('sku')
            ->filter(fn (mixed $sku): bool => is_string($sku))
            ->map(fn (string $sku): string => $this->normalize($sku))
            ->unique()
            ->values();

        if ($skus->isEmpty()) {
            return new Collection;
        }

        return Product::query()
            ->whereNotNull('sku')
            ->whereIn(DB::raw('LOWER(TRIM(sku))'), $skus->all())
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (Product $product): string => $this->normalize((string) $product->sku));
    }

    /** @param list<CanonicalInventoryProduct> $products @return array<string, Category> */
    private function categories(array $products): array
    {
        $names = collect($products)
            ->pluck('category')
            ->filter(fn (mixed $name): bool => is_string($name))
            ->mapWithKeys(fn (string $name): array => [$this->normalize($name) => trim($name)])
            ->all();

        if ($names === []) {
            return [];
        }

        $categories = Category::query()
            ->whereIn(DB::raw('LOWER(TRIM(name))'), array_keys($names))
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (Category $category): string => $this->normalize((string) $category->name))
            ->all();

        foreach ($names as $normalized => $name) {
            $categories[$normalized] ??= Category::query()->firstOrCreate(['name' => $name]);
        }

        return $categories;
    }

    /** @param array<string, Category> $categories @return array<string, mixed> */
    private function catalogAttributes(CanonicalInventoryProduct $row, array $categories): array
    {
        return [
            'category_id' => $row->category === null
                ? null
                : $categories[$this->normalize($row->category)]->getKey(),
            'name' => $row->name,
            'price' => $row->price,
            'cost' => $row->cost,
            'low_stock_threshold' => $row->lowStockThreshold,
            'uom' => $row->uom,
            'alt_uom' => $row->altUom,
            'alt_factor' => $row->altFactor,
            'alt_price' => $row->altPrice,
        ];
    }

    private function verifiedDataset(InventoryImportBatch $batch): InventoryImportDataset
    {
        $prefix = 'inventory-imports/'.$batch->getKey().'/';
        if ($batch->source_disk !== PrivateInventoryImportStorage::DISK
            || $batch->staged_disk !== PrivateInventoryImportStorage::DISK
            || ! is_string($batch->source_path)
            || ! str_starts_with($batch->source_path, $prefix)
            || $batch->staged_path !== $this->storage->stagedPath((string) $batch->getKey())
            || ! is_string($batch->staged_sha256)
        ) {
            throw InventoryImportWorkflowException::for('staged_invalid');
        }

        $this->storage->verifiedContents(
            $batch->source_path,
            (string) $batch->source_sha256,
            'source_hash_mismatch',
        );
        $staged = $this->storage->verifiedContents(
            $batch->staged_path,
            $batch->staged_sha256,
            'staged_hash_mismatch',
        );

        $dataset = $this->codec->decode($staged);
        if ($dataset->format !== $batch->adapter || count($dataset->products) !== (int) $batch->valid_rows) {
            throw InventoryImportWorkflowException::for('staged_invalid');
        }

        return $dataset;
    }

    private function expire(InventoryImportBatch $batch): void
    {
        try {
            $this->reports->write($batch, InventoryImportBatchStatus::Expired, [
                'total_rows' => (int) $batch->total_rows,
                'valid_rows' => (int) $batch->valid_rows,
                'invalid_rows' => (int) $batch->invalid_rows,
            ], 'batch_expired');
        } catch (Throwable) {
        }

        $batch->transitionTo(InventoryImportBatchStatus::Expired, [
            'safe_failure_code' => 'batch_expired',
        ]);
    }

    private function ensureCompletedReport(InventoryImportBatch $batch): void
    {
        if (is_string($batch->report_path) && $batch->report_path !== '') {
            $expectedHash = $batch->report_metadata['report_sha256'] ?? null;
            if (is_string($expectedHash) && strlen($expectedHash) === 64) {
                try {
                    $this->storage->verifiedContents($batch->report_path, $expectedHash, 'storage_failed');

                    return;
                } catch (InventoryImportWorkflowException) {
                    // Rebuild the safe report from durable batch counters below.
                }
            }
        }

        $this->reports->write($batch, InventoryImportBatchStatus::Completed, [
            'total_rows' => (int) $batch->total_rows,
            'valid_rows' => (int) $batch->valid_rows,
            'invalid_rows' => (int) $batch->invalid_rows,
            'created_rows' => (int) $batch->created_rows,
            'updated_rows' => (int) $batch->updated_rows,
            'skipped_rows' => (int) $batch->skipped_rows,
        ]);
    }

    private function assertContextAndId(string $batchId): void
    {
        if (! tenancy()->initialized || tenant() === null) {
            throw InventoryImportWorkflowException::for('tenant_context_missing');
        }
        if (! Str::isUuid($batchId)) {
            throw InventoryImportWorkflowException::for('batch_not_found');
        }
    }

    private function assertDispatchClaim(
        ?string $attemptToken,
        ?string $dispatchToken,
        ?int $attemptVersion,
        ?InventoryImportDuplicateStrategy $claimedStrategy,
    ): void {
        $provided = array_filter(
            [$attemptToken, $dispatchToken, $attemptVersion, $claimedStrategy],
            static fn (mixed $value): bool => $value !== null,
        );
        if ($provided === []) {
            return;
        }
        if (count($provided) !== 4
            || ! is_string($attemptToken)
            || ! Str::isUuid($attemptToken)
            || ! is_string($dispatchToken)
            || ! Str::isUuid($dispatchToken)
            || ! is_int($attemptVersion)
            || $attemptVersion < 1
        ) {
            throw InventoryImportWorkflowException::for('invalid_state');
        }
    }

    private function matchesDispatchClaim(
        InventoryImportBatch $batch,
        ?string $attemptToken,
        ?string $dispatchToken,
        ?int $attemptVersion,
        ?InventoryImportDuplicateStrategy $claimedStrategy,
    ): bool {
        if ($attemptToken === null
            && $dispatchToken === null
            && $attemptVersion === null
            && $claimedStrategy === null
        ) {
            return true;
        }

        return is_string($batch->confirmation_token)
            && hash_equals($batch->confirmation_token, (string) $attemptToken)
            && is_string($batch->dispatch_token)
            && hash_equals($batch->dispatch_token, (string) $dispatchToken)
            && (int) $batch->attempt_version === $attemptVersion
            && $batch->duplicate_strategy === $claimedStrategy;
    }

    /** @return array{batch: InventoryImportBatch, current: bool} */
    private function acknowledgeDispatch(
        string $batchId,
        ?string $attemptToken,
        ?string $dispatchToken,
        ?int $attemptVersion,
        ?InventoryImportDuplicateStrategy $claimedStrategy,
    ): array {
        return DB::connection('tenant')->transaction(function () use (
            $batchId,
            $attemptToken,
            $dispatchToken,
            $attemptVersion,
            $claimedStrategy,
        ): array {
            $batch = InventoryImportBatch::query()->whereKey($batchId)->lockForUpdate()->first();
            if ($batch === null) {
                throw InventoryImportWorkflowException::for('batch_not_found');
            }
            if (! $this->matchesDispatchClaim(
                $batch,
                $attemptToken,
                $dispatchToken,
                $attemptVersion,
                $claimedStrategy,
            )) {
                return ['batch' => $batch, 'current' => false];
            }
            if ($attemptToken === null) {
                return ['batch' => $batch, 'current' => true];
            }
            if ($batch->status === InventoryImportBatchStatus::Completed) {
                return ['batch' => $batch, 'current' => true];
            }
            if ($batch->status !== InventoryImportBatchStatus::Ready
                || ! in_array($batch->dispatch_state, ['dispatching', 'processing'], true)
            ) {
                return ['batch' => $batch, 'current' => false];
            }

            if ($batch->dispatch_state === 'dispatching') {
                $batch->forceFill([
                    'dispatch_state' => 'processing',
                    'worker_acknowledged_at' => now(),
                    'queue_dispatched_at' => now(),
                    'dispatch_lease_expires_at' => now()->addSeconds(max(
                        self::PROCESSING_LEASE_SECONDS,
                        (int) config('imports.inventory.dispatch_lease_seconds', 600),
                    )),
                ])->save();
            }

            return ['batch' => $batch->fresh(), 'current' => true];
        }, 3);
    }

    private function normalize(string $value): string
    {
        return Str::lower(trim($value));
    }
}

<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Contracts\Imports\InventoryImportAdapter;
use App\Enums\InventoryImportBatchStatus;
use App\Enums\InventoryImportDuplicateStrategy;
use App\Exceptions\Imports\InventoryImportException;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Models\InventoryImportBatch;
use App\Models\Product;
use App\Models\User;
use App\Services\Imports\Adapters\CessnetSqlInventoryImportAdapter;
use App\Services\Imports\Adapters\CsvInventoryImportAdapter;
use App\Services\Imports\Adapters\XlsxInventoryImportAdapter;
use App\Services\Imports\InventoryImportAdapterRegistry;
use App\Services\Imports\InventoryImportDatasetCodec;
use App\Services\Imports\InventoryImportReportWriter;
use App\Services\Imports\PrivateInventoryImportStorage;
use App\Services\Imports\TenantInventoryImportLock;
use App\ValueObjects\Imports\CanonicalInventoryProduct;
use App\ValueObjects\Imports\InventoryImportRowError;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class PrepareInventoryImportAction
{
    public function __construct(
        private readonly InventoryImportAdapterRegistry $adapters,
        private readonly InventoryImportDatasetCodec $codec,
        private readonly PrivateInventoryImportStorage $storage,
        private readonly InventoryImportReportWriter $reports,
        private readonly TenantInventoryImportLock $lock,
    ) {}

    /** @param array<string, string> $mapping */
    public function execute(
        InventoryImportSource $source,
        string $originalFilename,
        User $actor,
        InventoryImportDuplicateStrategy $strategy = InventoryImportDuplicateStrategy::Fail,
        array $mapping = [],
    ): InventoryImportBatch {
        $this->assertTenantContext();
        ksort($mapping);
        $adapter = $this->adapters->for($source);
        $adapterId = $this->adapterId($adapter);
        $sourceHash = hash_file('sha256', $source->path);
        if (! is_string($sourceHash)) {
            throw InventoryImportWorkflowException::for('storage_failed');
        }

        $fingerprint = hash('sha256', json_encode([
            'source_sha256' => $sourceHash,
            'adapter' => $adapterId,
            'adapter_version' => '1',
            'worksheet' => $source->selectedWorksheet,
            'mapping' => $mapping,
            'duplicate_strategy' => $strategy->value,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $existing = InventoryImportBatch::query()
            ->where('idempotency_fingerprint', $fingerprint)
            ->first();
        if ($existing !== null) {
            if ($existing->status === InventoryImportBatchStatus::Uploaded) {
                return $this->prepareExisting($existing, $strategy, $mapping, $source->selectedWorksheet);
            }

            return $existing;
        }

        $batchId = (string) Str::uuid();
        $sourcePath = $this->storage->sourcePath($batchId, $source->extension);
        $storedHash = $this->storage->putFileImmutable($sourcePath, $source->path);
        if (! hash_equals($sourceHash, $storedHash)) {
            $this->storage->deleteDirectory($batchId);
            throw InventoryImportWorkflowException::for('source_hash_mismatch');
        }

        $batch = new InventoryImportBatch([
            'actor_id' => $actor->getKey(),
            'adapter' => $adapterId,
            'adapter_version' => '1',
            'source_sha256' => $storedHash,
            'idempotency_fingerprint' => $fingerprint,
            'source_disk' => PrivateInventoryImportStorage::DISK,
            'source_path' => $sourcePath,
            'original_filename' => $this->safeFilename($originalFilename),
            'sheet_name' => $source->selectedWorksheet,
            'mapping' => $mapping,
            'duplicate_strategy' => $strategy,
            'expires_at' => now()->addHours((int) config('imports.inventory.batch_ttl_hours', 24)),
        ]);
        $batch->setAttribute($batch->getKeyName(), $batchId);

        try {
            $batch->save();
        } catch (UniqueConstraintViolationException) {
            $this->storage->deleteDirectory($batchId);

            $existing = InventoryImportBatch::query()
                ->where('idempotency_fingerprint', $fingerprint)
                ->first();

            if ($existing === null) {
                throw InventoryImportWorkflowException::for('import_failed');
            }
            if ($existing->status === InventoryImportBatchStatus::Uploaded) {
                return $this->prepareExisting($existing, $strategy, $mapping, $source->selectedWorksheet);
            }

            return $existing;
        } catch (Throwable $exception) {
            $this->storage->deleteDirectory($batchId);
            throw $exception;
        }

        return $this->prepareExisting($batch, $strategy, $mapping, $source->selectedWorksheet, 0);
    }

    /** @param array<string, string> $mapping */
    public function prepareExisting(
        InventoryImportBatch $batch,
        InventoryImportDuplicateStrategy $strategy,
        array $mapping = [],
        ?string $worksheet = null,
        ?int $expectedVersion = null,
    ): InventoryImportBatch {
        $this->assertTenantContext();
        ksort($mapping);
        $batchId = (string) $batch->getKey();
        $mappingFingerprint = $this->mappingFingerprint($batch, $worksheet, $mapping);

        return $this->lock->runForBatch($batchId, function () use (
            $batchId,
            $strategy,
            $mapping,
            $worksheet,
            $expectedVersion,
            $mappingFingerprint,
        ): InventoryImportBatch {
            $claim = DB::connection('tenant')->transaction(function () use (
                $batchId,
                $strategy,
                $mapping,
                $worksheet,
                $expectedVersion,
                $mappingFingerprint,
            ): array {
                $locked = InventoryImportBatch::query()->whereKey($batchId)->lockForUpdate()->first();
                if ($locked === null) {
                    throw InventoryImportWorkflowException::for('batch_not_found');
                }
                if ($locked->expires_at !== null && $locked->expires_at->isPast()) {
                    if (! $locked->isTerminal()) {
                        $locked->forceFill([
                            'status' => InventoryImportBatchStatus::Expired,
                            'safe_failure_code' => 'batch_expired',
                            'validation_lease_expires_at' => null,
                            'version' => (int) $locked->version + 1,
                        ])->save();
                    }

                    throw InventoryImportWorkflowException::for('batch_expired');
                }

                if ($locked->status === InventoryImportBatchStatus::Ready
                    && $this->sameFingerprint($locked->mapping_fingerprint, $mappingFingerprint)
                ) {
                    return ['batch' => $locked, 'claimed' => false, 'version' => (int) $locked->version];
                }

                $recovering = $locked->status === InventoryImportBatchStatus::Validating
                    && $this->sameFingerprint($locked->mapping_fingerprint, $mappingFingerprint)
                    && ($locked->validation_lease_expires_at === null
                        || $locked->validation_lease_expires_at->isPast());

                if ($locked->status !== InventoryImportBatchStatus::Uploaded && ! $recovering) {
                    throw InventoryImportWorkflowException::for('invalid_state');
                }
                if (! $recovering && $expectedVersion !== null && (int) $locked->version !== $expectedVersion) {
                    throw InventoryImportWorkflowException::for('stale_batch');
                }

                $claimVersion = (int) $locked->version + 1;
                $locked->forceFill([
                    'status' => InventoryImportBatchStatus::Validating,
                    'sheet_name' => $worksheet,
                    'mapping' => $mapping,
                    'mapping_fingerprint' => $mappingFingerprint,
                    'duplicate_strategy' => $strategy,
                    'validation_lease_expires_at' => now()->addSeconds(max(
                        30,
                        (int) config('imports.inventory.validation_lease_seconds', 120),
                    )),
                    'safe_failure_code' => null,
                    'version' => $claimVersion,
                ])->save();

                return ['batch' => $locked, 'claimed' => true, 'version' => $claimVersion];
            }, 3);

            if (! $claim['claimed']) {
                return $claim['batch']->fresh();
            }

            return $this->validateAndStage(
                $claim['batch'],
                $worksheet,
                $mapping,
                $mappingFingerprint,
                $claim['version'],
            );
        });
    }

    private function assertTenantContext(): void
    {
        if (! tenancy()->initialized || tenant() === null) {
            throw InventoryImportWorkflowException::for('tenant_context_missing');
        }
    }

    private function adapterId(InventoryImportAdapter $adapter): string
    {
        return match ($adapter::class) {
            CsvInventoryImportAdapter::class => 'csv',
            XlsxInventoryImportAdapter::class => 'xlsx',
            CessnetSqlInventoryImportAdapter::class => 'cessnet_sql_v1',
            default => throw InventoryImportWorkflowException::for('import_failed'),
        };
    }

    private function safeFilename(string $filename): string
    {
        $name = basename(str_replace('\\', '/', $filename));
        $name = preg_replace('/[^\pL\pN._ -]+/u', '_', $name) ?? 'inventory-import';

        return Str::limit(trim($name) ?: 'inventory-import', 255, '');
    }

    /** @param array<string, string> $mapping */
    private function validateAndStage(
        InventoryImportBatch $batch,
        ?string $worksheet,
        array $mapping,
        string $mappingFingerprint,
        int $claimVersion,
    ): InventoryImportBatch {
        $batchId = (string) $batch->getKey();

        try {
            $this->storage->verifiedContents(
                (string) $batch->source_path,
                (string) $batch->source_sha256,
                'source_hash_mismatch',
            );
            $persistedSource = new InventoryImportSource(
                $this->storage->absolutePath((string) $batch->source_path),
                (string) $batch->original_filename,
                $this->storage->root(),
                $worksheet,
            );
            $adapter = $this->adapters->for($persistedSource);
            if ($this->adapterId($adapter) !== $batch->adapter) {
                throw InventoryImportWorkflowException::for('source_hash_mismatch');
            }

            $dataset = $adapter->parse($persistedSource, $mapping);
            if (! $dataset->isValid()) {
                $invalidRows = count(array_unique(array_map(
                    static fn ($error): int => $error->row,
                    $dataset->errors,
                )));
                $this->failClaim(
                    $batch,
                    $mappingFingerprint,
                    $claimVersion,
                    'validation_failed',
                    $dataset->sourceRowCount,
                    $invalidRows,
                    $dataset->errors,
                );

                throw InventoryImportWorkflowException::for('validation_failed');
            }

            $staged = $this->codec->encode($dataset);
            $stagedPath = $this->storage->stagedPath($batchId);
            $stagedHash = $this->storage->putRecoverable($stagedPath, $staged);
            $existingSkuCount = $this->existingSkuCount($dataset->products);

            return DB::connection('tenant')->transaction(function () use (
                $batchId,
                $mappingFingerprint,
                $claimVersion,
                $stagedHash,
                $stagedPath,
                $dataset,
                $existingSkuCount,
            ): InventoryImportBatch {
                $locked = InventoryImportBatch::query()->whereKey($batchId)->lockForUpdate()->first();
                if (! $this->ownsClaim($locked, $mappingFingerprint, $claimVersion)) {
                    throw InventoryImportWorkflowException::for('stale_batch');
                }

                $locked->forceFill([
                    'status' => InventoryImportBatchStatus::Ready,
                    'staged_sha256' => $stagedHash,
                    'staged_disk' => PrivateInventoryImportStorage::DISK,
                    'staged_path' => $stagedPath,
                    'mapping' => $dataset->mapping,
                    'total_rows' => $dataset->sourceRowCount,
                    'valid_rows' => count($dataset->products),
                    'invalid_rows' => 0,
                    'existing_sku_count' => $existingSkuCount,
                    'new_row_count' => max(0, count($dataset->products) - $existingSkuCount),
                    'validated_at' => now(),
                    'validation_lease_expires_at' => null,
                    'version' => $claimVersion + 1,
                ])->save();

                return $locked;
            }, 3)->fresh();
        } catch (InventoryImportWorkflowException $exception) {
            if (! in_array($exception->safeCode, ['stale_batch', 'invalid_state'], true)) {
                $this->failClaim($batch, $mappingFingerprint, $claimVersion, $exception->safeCode);
            }
            throw $exception;
        } catch (InventoryImportException $exception) {
            $this->failClaim($batch, $mappingFingerprint, $claimVersion, $exception->safeCode);
            throw $exception;
        } catch (Throwable $exception) {
            Log::error('Inventory import preparation failed.', [
                'tenant_id' => (string) tenant()->getTenantKey(),
                'batch_id' => $batchId,
                'error_code' => 'import_failed',
                'exception_type' => $exception::class,
            ]);
            $this->failClaim($batch, $mappingFingerprint, $claimVersion, 'import_failed');
            throw InventoryImportWorkflowException::for('import_failed');
        }
    }

    /** @param list<InventoryImportRowError> $errors */
    private function failClaim(
        InventoryImportBatch $batch,
        string $mappingFingerprint,
        int $claimVersion,
        string $safeCode,
        ?int $totalRows = null,
        ?int $invalidRows = null,
        array $errors = [],
    ): void {
        DB::connection('tenant')->transaction(function () use (
            $batch,
            $mappingFingerprint,
            $claimVersion,
            $safeCode,
            $totalRows,
            $invalidRows,
            $errors,
        ): void {
            $batch = InventoryImportBatch::query()->whereKey($batch->getKey())->lockForUpdate()->first();
            if (! $this->ownsClaim($batch, $mappingFingerprint, $claimVersion)) {
                return;
            }

            $counts = [
                'total_rows' => $totalRows ?? (int) $batch->total_rows,
                'valid_rows' => max(0, ($totalRows ?? (int) $batch->total_rows) - ($invalidRows ?? 0)),
                'invalid_rows' => $invalidRows ?? (int) $batch->invalid_rows,
            ];
            try {
                $this->reports->write($batch, InventoryImportBatchStatus::Failed, $counts, $safeCode, $errors);
            } catch (Throwable) {
                // Keep the safe terminal state durable even if report storage is unavailable.
            }
            $batch->forceFill([
                'status' => InventoryImportBatchStatus::Failed,
                ...$counts,
                'safe_failure_code' => $safeCode,
                'failed_at' => now(),
                'validation_lease_expires_at' => null,
                'version' => $claimVersion + 1,
            ])->save();
        }, 3);
    }

    private function mappingFingerprint(
        InventoryImportBatch $batch,
        ?string $worksheet,
        array $mapping,
    ): string {
        return hash('sha256', json_encode([
            'source_sha256' => (string) $batch->source_sha256,
            'adapter' => (string) $batch->adapter,
            'adapter_version' => (string) $batch->adapter_version,
            'worksheet' => $worksheet,
            'mapping' => $mapping,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function sameFingerprint(mixed $actual, string $expected): bool
    {
        return is_string($actual) && strlen($actual) === 64 && hash_equals($expected, $actual);
    }

    private function ownsClaim(
        ?InventoryImportBatch $batch,
        string $mappingFingerprint,
        int $claimVersion,
    ): bool {
        return $batch !== null
            && $batch->status === InventoryImportBatchStatus::Validating
            && (int) $batch->version === $claimVersion
            && $this->sameFingerprint($batch->mapping_fingerprint, $mappingFingerprint);
    }

    /** @param list<CanonicalInventoryProduct> $products */
    private function existingSkuCount(array $products): int
    {
        $skus = collect($products)
            ->pluck('sku')
            ->filter(static fn (mixed $sku): bool => is_string($sku) && trim($sku) !== '')
            ->map(static fn (string $sku): string => Str::lower(trim($sku)))
            ->unique()
            ->values();

        if ($skus->isEmpty()) {
            return 0;
        }

        return Product::query()
            ->whereNotNull('sku')
            ->whereIn(DB::raw('LOWER(TRIM(sku))'), $skus->all())
            ->distinct()
            ->count();
    }
}

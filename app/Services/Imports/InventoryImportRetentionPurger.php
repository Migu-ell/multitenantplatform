<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\InventoryImportBatchStatus;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Models\InventoryImportBatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

final class InventoryImportRetentionPurger
{
    public function __construct(
        private readonly PrivateInventoryImportStorage $storage,
        private readonly InventoryImportReportWriter $reports,
    ) {}

    /** @return array{expired: int, source: int, staged: int, report: int} */
    public function purgeTenant(): array
    {
        if (! tenancy()->initialized || tenant() === null) {
            throw InventoryImportWorkflowException::for('tenant_context_missing');
        }

        $totals = ['expired' => 0, 'source' => 0, 'staged' => 0, 'report' => 0];
        InventoryImportBatch::query()
            ->orderBy('id')
            ->chunkById(100, function ($batches) use (&$totals): void {
                foreach ($batches as $batch) {
                    $result = $this->purgeBatch((string) $batch->getKey());
                    foreach ($totals as $key => $value) {
                        $totals[$key] = $value + $result[$key];
                    }
                }
            }, 'id');

        return $totals;
    }

    /** @return array{expired: int, source: int, staged: int, report: int} */
    private function purgeBatch(string $batchId): array
    {
        return DB::connection('tenant')->transaction(function () use ($batchId): array {
            $batch = InventoryImportBatch::query()->whereKey($batchId)->lockForUpdate()->first();
            $result = ['expired' => 0, 'source' => 0, 'staged' => 0, 'report' => 0];
            if ($batch === null) {
                return $result;
            }

            if (in_array($batch->status, [
                InventoryImportBatchStatus::Uploaded,
                InventoryImportBatchStatus::Validating,
                InventoryImportBatchStatus::Ready,
            ], true) && $batch->expires_at?->isPast()) {
                try {
                    $this->reports->write($batch, InventoryImportBatchStatus::Expired, [
                        'total_rows' => (int) $batch->total_rows,
                        'valid_rows' => (int) $batch->valid_rows,
                        'invalid_rows' => (int) $batch->invalid_rows,
                    ], 'batch_expired');
                } catch (Throwable) {
                    // The batch state remains authoritative when report storage is unavailable.
                }

                $batch->forceFill([
                    'status' => InventoryImportBatchStatus::Expired,
                    'safe_failure_code' => 'batch_expired',
                    'validation_lease_expires_at' => null,
                    'version' => (int) $batch->version + 1,
                ])->save();
                $result['expired'] = 1;
            }

            if (! $batch->isTerminal()) {
                return $result;
            }

            $terminalAt = $this->terminalAt($batch);
            $draftExpired = $batch->status === InventoryImportBatchStatus::Expired
                && $batch->expires_at?->isPast();
            $sourceDue = $draftExpired || $terminalAt->lte(now()->subHours(max(
                1,
                (int) config('imports.inventory.source_retention_hours', 24),
            )));
            $stagedDue = $draftExpired || $terminalAt->lte(now()->subHours(max(
                1,
                (int) config('imports.inventory.staged_retention_hours', 24),
            )));
            $reportDue = $terminalAt->lte(now()->subDays(max(
                1,
                (int) config('imports.inventory.report_retention_days', 30),
            )));

            if ($sourceDue && is_string($batch->source_path)) {
                $this->storage->deleteFileForBatch($batchId, $batch->source_path);
                $batch->forceFill([
                    'source_disk' => null,
                    'source_path' => null,
                    'original_filename' => null,
                    'sheet_name' => null,
                    'delimiter' => null,
                    'mapping' => null,
                    'inspection_metadata' => null,
                ]);
                $result['source'] = 1;
            }

            if ($stagedDue && is_string($batch->staged_path)) {
                $this->storage->deleteFileForBatch($batchId, $batch->staged_path);
                $batch->forceFill([
                    'staged_sha256' => null,
                    'staged_disk' => null,
                    'staged_path' => null,
                ]);
                $result['staged'] = 1;
            }

            if ($reportDue && is_string($batch->report_path)) {
                $this->storage->deleteFileForBatch($batchId, $batch->report_path);
                $batch->forceFill([
                    'report_disk' => null,
                    'report_path' => null,
                ]);
                $result['report'] = 1;
            }

            if ($batch->isDirty()) {
                $batch->save();
            }

            return $result;
        }, 3);
    }

    private function terminalAt(InventoryImportBatch $batch): Carbon
    {
        return Carbon::instance(
            $batch->completed_at
                ?? $batch->failed_at
                ?? $batch->expires_at
                ?? $batch->updated_at
                ?? now(),
        );
    }
}

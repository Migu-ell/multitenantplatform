<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\InventoryImportBatchStatus;
use App\Models\InventoryImportBatch;
use App\ValueObjects\Imports\InventoryImportRowError;
use Illuminate\Support\Str;

final class InventoryImportPresenter
{
    private const FAILURE_MESSAGES = [
        'validation_failed' => 'Some rows could not be validated. Correct the source file and start a new import.',
        'duplicate_sku' => 'At least one SKU already exists in this shop. Choose Skip or Update and try again.',
        'draft_product' => 'An existing SKU belongs to a draft product. Review the draft before importing updates.',
        'batch_expired' => 'This import expired before it was confirmed. Start a new import.',
        'source_hash_mismatch' => 'The uploaded file failed its integrity check. Upload it again.',
        'staged_hash_mismatch' => 'The prepared data failed its integrity check. Start a new import.',
        'lock_timeout' => 'Another inventory import is running. Wait for it to finish, then try again.',
        'import_failed' => 'The import could not be completed. Start a new import or contact the platform operator.',
        'approval_missing' => 'This import has no recorded approver. No inventory was changed. Keep the source for manager reconciliation.',
        'validation_interrupted' => 'Validation was interrupted safely. Review the mapping and try again.',
    ];

    /** @return array<string, mixed> */
    public function viewData(InventoryImportBatch $batch): array
    {
        $batch->refresh();
        $status = $this->effectiveStatus($batch);
        $queued = $batch->queued_at !== null && ! $batch->isTerminal();

        return [
            'id' => (string) $batch->getKey(),
            'status' => $status,
            'status_label' => $queued ? 'Queued' : Str::headline($status),
            'adapter_label' => match ($batch->adapter) {
                'csv' => 'CSV spreadsheet',
                'xlsx' => 'Excel workbook',
                'cessnet_sql_v1' => 'CESSNET legacy export',
                default => 'Inventory file',
            },
            'total_rows' => (int) $batch->total_rows,
            'valid_rows' => (int) $batch->valid_rows,
            'invalid_rows' => (int) $batch->invalid_rows,
            'existing_sku_count' => (int) $batch->existing_sku_count,
            'new_row_count' => (int) $batch->new_row_count,
            'created_rows' => (int) $batch->created_rows,
            'updated_rows' => (int) $batch->updated_rows,
            'skipped_rows' => (int) $batch->skipped_rows,
            'duplicate_strategy' => $batch->duplicate_strategy->value,
            'queued' => $queued,
            'terminal' => in_array($status, ['completed', 'failed', 'expired'], true),
            'failure_message' => $this->failureMessage($batch),
            'errors' => $this->safeErrors($batch),
            'expires_at' => $batch->expires_at?->toIso8601String(),
            'updated_at' => $batch->updated_at?->toIso8601String(),
            'retry_url' => $status === InventoryImportBatchStatus::Uploaded->value
                ? route('app.products.import.mapping', $batch)
                : null,
        ];
    }

    /** @return list<array{row: int, field: string, message: string}> */
    public function safeErrors(InventoryImportBatch $batch): array
    {
        $errors = $batch->report_metadata['errors'] ?? [];
        if (! is_array($errors)) {
            return [];
        }

        return collect($errors)
            ->filter(static fn (mixed $error): bool => is_array($error)
                && is_int($error['row'] ?? null)
                && is_string($error['field'] ?? null)
                && is_string($error['code'] ?? null))
            ->take(100)
            ->map(static function (array $error): array {
                $safe = new InventoryImportRowError(
                    $error['row'],
                    Str::headline($error['field']),
                    $error['code'],
                );

                return [
                    'row' => $safe->row,
                    'field' => $safe->field,
                    'message' => $safe->message,
                ];
            })
            ->values()
            ->all();
    }

    private function effectiveStatus(InventoryImportBatch $batch): string
    {
        if (! $batch->isTerminal() && $batch->expires_at?->isPast()) {
            return InventoryImportBatchStatus::Expired->value;
        }

        return $batch->status->value;
    }

    private function failureMessage(InventoryImportBatch $batch): ?string
    {
        if ($this->effectiveStatus($batch) === InventoryImportBatchStatus::Expired->value) {
            return self::FAILURE_MESSAGES['batch_expired'];
        }

        if ($batch->safe_failure_code === null) {
            return null;
        }

        return self::FAILURE_MESSAGES[$batch->safe_failure_code]
            ?? 'The import stopped safely. Start a new import or contact the platform operator.';
    }
}

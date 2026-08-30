<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\InventoryImportBatchStatus;
use App\Models\InventoryImportBatch;
use App\ValueObjects\Imports\InventoryImportRowError;

final class InventoryImportReportWriter
{
    public function __construct(private readonly PrivateInventoryImportStorage $storage) {}

    /**
     * @param  list<InventoryImportRowError>  $errors
     * @param  array<string, int>  $counts
     * @return array<string, mixed>
     */
    public function write(
        InventoryImportBatch $batch,
        InventoryImportBatchStatus $status,
        array $counts,
        ?string $failureCode = null,
        array $errors = [],
    ): array {
        $metadata = [
            'batch_id' => (string) $batch->getKey(),
            'status' => $status->value,
            'adapter' => (string) $batch->adapter,
            'total_rows' => (int) ($counts['total_rows'] ?? 0),
            'valid_rows' => (int) ($counts['valid_rows'] ?? 0),
            'invalid_rows' => (int) ($counts['invalid_rows'] ?? 0),
            'created_rows' => (int) ($counts['created_rows'] ?? 0),
            'updated_rows' => (int) ($counts['updated_rows'] ?? 0),
            'skipped_rows' => (int) ($counts['skipped_rows'] ?? 0),
            'safe_failure_code' => $failureCode,
            'errors' => array_map(
                static fn (InventoryImportRowError $error): array => [
                    'row' => $error->row,
                    'field' => $error->field,
                    'code' => $error->code,
                ],
                $errors,
            ),
        ];

        $path = $this->storage->reportPath((string) $batch->getKey());
        $contents = json_encode(
            $metadata,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        $metadata['report_sha256'] = $this->storage->putRecoverable($path, $contents);

        $batch->forceFill([
            'report_disk' => PrivateInventoryImportStorage::DISK,
            'report_path' => $path,
            'report_metadata' => $metadata,
        ])->save();

        return $metadata;
    }
}

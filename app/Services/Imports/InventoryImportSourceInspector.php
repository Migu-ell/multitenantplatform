<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Models\InventoryImportBatch;
use App\Services\Imports\Adapters\CessnetSqlInventoryImportAdapter;
use App\Services\Imports\Readers\SafeCsvInventoryReader;
use App\Services\Imports\Readers\SafeXlsxInventoryReader;
use App\ValueObjects\Imports\InventoryImportSource;

final class InventoryImportSourceInspector
{
    public function __construct(
        private readonly SafeCsvInventoryReader $csv,
        private readonly SafeXlsxInventoryReader $xlsx,
        private readonly CessnetSqlInventoryImportAdapter $cessnet,
        private readonly PrivateInventoryImportStorage $storage,
    ) {}

    /**
     * @return array{
     *     adapter: string,
     *     headers: list<string>,
     *     worksheets: list<string>,
     *     selected_worksheet: string|null,
     *     source_rows: int,
     *     read_only_mapping: bool
     * }
     */
    public function inspect(InventoryImportBatch $batch, ?string $worksheet = null): array
    {
        $this->assertContext($batch);
        $cached = $this->cachedInspection($batch, $worksheet);
        if ($cached !== null) {
            return $cached;
        }

        $this->storage->verifiedContents(
            (string) $batch->source_path,
            (string) $batch->source_sha256,
            'source_hash_mismatch',
        );

        if ($batch->adapter === 'csv') {
            $data = $this->csv->read($this->source($batch));

            return $this->remember($batch, [
                'adapter' => 'csv',
                'headers' => $data->headers,
                'worksheets' => [],
                'selected_worksheet' => null,
                'source_rows' => count($data->rows),
                'read_only_mapping' => false,
            ]);
        }

        if ($batch->adapter === 'xlsx') {
            $source = $this->source($batch);
            $worksheets = $this->xlsx->worksheetNames($source);
            $selected = $worksheet ?? $batch->sheet_name ?? $worksheets[0] ?? null;
            if ($selected === null || ! in_array($selected, $worksheets, true)) {
                throw InventoryImportWorkflowException::for('validation_failed');
            }

            $data = $this->xlsx->read($this->source($batch, $selected));

            return $this->remember($batch, [
                'adapter' => 'xlsx',
                'headers' => $data->headers,
                'worksheets' => $worksheets,
                'selected_worksheet' => $selected,
                'source_rows' => count($data->rows),
                'read_only_mapping' => false,
            ]);
        }

        if ($batch->adapter === 'cessnet_sql_v1') {
            $dataset = $this->cessnet->parse($this->source($batch));

            return $this->remember($batch, [
                'adapter' => 'cessnet_sql_v1',
                'headers' => [],
                'worksheets' => [],
                'selected_worksheet' => null,
                'source_rows' => $dataset->sourceRowCount,
                'read_only_mapping' => true,
            ]);
        }

        throw InventoryImportWorkflowException::for('batch_not_found');
    }

    private function source(InventoryImportBatch $batch, ?string $worksheet = null): InventoryImportSource
    {
        return new InventoryImportSource(
            $this->storage->absolutePath((string) $batch->source_path),
            (string) $batch->original_filename,
            $this->storage->root(),
            $worksheet,
        );
    }

    private function assertContext(InventoryImportBatch $batch): void
    {
        if (! tenancy()->initialized || tenant() === null || ! $batch->exists) {
            throw InventoryImportWorkflowException::for('batch_not_found');
        }
    }

    /** @return array{adapter: string, headers: list<string>, worksheets: list<string>, selected_worksheet: string|null, source_rows: int, read_only_mapping: bool}|null */
    private function cachedInspection(InventoryImportBatch $batch, ?string $worksheet): ?array
    {
        $metadata = $batch->inspection_metadata;
        if (! is_array($metadata) || ($metadata['adapter'] ?? null) !== $batch->adapter) {
            return null;
        }

        $key = $worksheet ?? $batch->sheet_name ?? '__default__';
        $inspection = $metadata['inspections'][$key] ?? null;

        return is_array($inspection) ? $inspection : null;
    }

    /**
     * @param  array{adapter: string, headers: list<string>, worksheets: list<string>, selected_worksheet: string|null, source_rows: int, read_only_mapping: bool}  $inspection
     * @return array{adapter: string, headers: list<string>, worksheets: list<string>, selected_worksheet: string|null, source_rows: int, read_only_mapping: bool}
     */
    private function remember(InventoryImportBatch $batch, array $inspection): array
    {
        $metadata = is_array($batch->inspection_metadata) ? $batch->inspection_metadata : [];
        if (($metadata['adapter'] ?? null) !== $batch->adapter) {
            $metadata = ['adapter' => $batch->adapter, 'inspections' => []];
        }

        $key = $inspection['selected_worksheet'] ?? '__default__';
        $metadata['inspections'][$key] = $inspection;
        $batch->forceFill(['inspection_metadata' => $metadata])->save();

        return $inspection;
    }
}

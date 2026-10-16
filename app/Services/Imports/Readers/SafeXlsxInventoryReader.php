<?php

namespace App\Services\Imports\Readers;

use App\Exceptions\Imports\InventoryImportException;
use App\ValueObjects\Imports\InventoryImportSource;
use App\ValueObjects\Imports\TabularImportData;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Throwable;
use ZipArchive;

final class SafeXlsxInventoryReader
{
    public function __construct(private readonly string $configPrefix = 'imports.inventory') {}

    private function limit(string $key, int|float $default): int|float
    {
        return config($this->configPrefix.'.'.$key, config('imports.inventory.'.$key, $default));
    }

    /** @return list<string> */
    public function worksheetNames(InventoryImportSource $source): array
    {
        $this->preflightArchive($source->path);

        try {
            $reader = new Xlsx;
            $names = $reader->listWorksheetNames($source->path);
        } catch (Throwable) {
            throw InventoryImportException::for('invalid_xlsx');
        }

        if ($names === []
            || count($names) > (int) $this->limit('xlsx.max_worksheets', 32)
        ) {
            throw InventoryImportException::for('worksheet_limit');
        }

        return array_values(array_map(static fn (mixed $name): string => (string) $name, $names));
    }

    public function read(InventoryImportSource $source): TabularImportData
    {
        $this->preflightArchive($source->path);

        $spreadsheet = null;
        try {
            $reader = new Xlsx;
            $reader->setReadDataOnly(false);
            $reader->setReadEmptyCells(false);
            $reader->setIncludeCharts(false);

            $worksheetInfo = $reader->listWorksheetInfo($source->path);
            if ($worksheetInfo === []
                || count($worksheetInfo) > (int) $this->limit('xlsx.max_worksheets', 32)) {
                throw InventoryImportException::for('worksheet_limit');
            }

            $selectedWorksheet = $source->selectedWorksheet ?? $worksheetInfo[0]['worksheetName'];
            $selectedInfo = collect($worksheetInfo)->firstWhere('worksheetName', $selectedWorksheet);
            if (! is_array($selectedInfo)) {
                throw InventoryImportException::for('worksheet_required');
            }

            $maximumRows = (int) $this->limit('max_rows', 5_000) + 1;
            $maximumColumns = (int) $this->limit('max_columns', 32);
            if ((int) $selectedInfo['totalRows'] > $maximumRows) {
                throw InventoryImportException::for('record_limit');
            }
            if ((int) $selectedInfo['totalColumns'] > $maximumColumns) {
                throw InventoryImportException::for('column_limit');
            }
            $maximumLoadedCells = $this->limit('xlsx.max_loaded_cells', 0);
            if ($maximumLoadedCells > 0
                && (int) $selectedInfo['totalRows'] * (int) $selectedInfo['totalColumns'] > $maximumLoadedCells) {
                throw InventoryImportException::for('record_limit');
            }

            $reader->setLoadSheetsOnly([$selectedWorksheet]);
            $reader->setReadFilter(new BoundedWorksheetReadFilter(
                $selectedWorksheet,
                $maximumRows,
                $maximumColumns,
            ));
            $spreadsheet = $reader->load($source->path);
            $worksheet = $spreadsheet->getSheetByName($selectedWorksheet);
            if ($worksheet === null) {
                throw InventoryImportException::for('worksheet_required');
            }

            $highestRow = $worksheet->getHighestDataRow();
            $highestColumn = Coordinate::columnIndexFromString($worksheet->getHighestDataColumn());
            if ($highestRow > $maximumRows) {
                throw InventoryImportException::for('record_limit');
            }
            if ($highestColumn > $maximumColumns) {
                throw InventoryImportException::for('column_limit');
            }

            $rows = [];
            for ($rowNumber = 1; $rowNumber <= $highestRow; $rowNumber++) {
                $values = [];
                $hasValue = false;
                for ($column = 1; $column <= $highestColumn; $column++) {
                    $cell = $worksheet->getCell(Coordinate::stringFromColumnIndex($column).$rowNumber);
                    if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                        throw InventoryImportException::for('formula_not_allowed');
                    }

                    $value = $cell->getValue();
                    if ($value instanceof RichText) {
                        $value = $value->getPlainText();
                    } elseif (is_bool($value)) {
                        $value = $value ? '1' : '0';
                    } elseif (is_int($value) || is_float($value)) {
                        $value = (string) $value;
                    } elseif ($value !== null && ! is_string($value)) {
                        throw InventoryImportException::for('invalid_xlsx');
                    }

                    if (is_string($value) && mb_strlen($value) > (int) $this->limit('max_cell_characters', 4_096)) {
                        throw InventoryImportException::for('cell_limit');
                    }

                    $value = $value === null || trim($value) === '' ? null : trim($value);
                    $hasValue = $hasValue || $value !== null;
                    $values[] = $value;
                }

                if ($hasValue) {
                    $rows[] = ['row' => $rowNumber, 'values' => $values];
                }
            }

            if ($rows === []) {
                throw InventoryImportException::for('no_records');
            }

            $headerRow = array_shift($rows);
            $headers = array_map(static fn (?string $value): string => $value ?? '', $headerRow['values']);

            if ($rows === []) {
                throw InventoryImportException::for('no_records');
            }

            return new TabularImportData($headers, $rows);
        } catch (InventoryImportException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw InventoryImportException::for('invalid_xlsx');
        } finally {
            if ($spreadsheet instanceof Spreadsheet) {
                $spreadsheet->disconnectWorksheets();
            }
        }
    }

    private function preflightArchive(string $path): void
    {
        $size = filesize($path);
        if ($size === false) {
            throw InventoryImportException::for('file_unreadable');
        }
        if ($size > (int) $this->limit('max_file_bytes', 10_485_760)) {
            throw InventoryImportException::for('file_too_large');
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw InventoryImportException::for('invalid_xlsx');
        }

        try {
            if ($zip->numFiles > (int) $this->limit('xlsx.max_zip_entries', 1_024)) {
                throw InventoryImportException::for('unsafe_archive');
            }

            $totalUncompressed = 0;
            $maxUncompressed = (int) $this->limit('xlsx.max_uncompressed_bytes', 67_108_864);
            $maxRatio = (float) $this->limit('xlsx.max_compression_ratio', 100);

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if (! is_array($stat)) {
                    throw InventoryImportException::for('unsafe_archive');
                }

                $name = (string) ($stat['name'] ?? '');
                $this->assertSafeArchivePath($name);
                $lowerName = strtolower($name);
                if (str_contains($lowerName, 'vbaproject.bin') || str_contains($lowerName, '/activex/')) {
                    throw InventoryImportException::for('macro_not_allowed');
                }
                if (($stat['encryption_method'] ?? 0) !== 0) {
                    throw InventoryImportException::for('encrypted_archive');
                }

                $entrySize = (int) ($stat['size'] ?? 0);
                $compressedSize = (int) ($stat['comp_size'] ?? 0);
                $totalUncompressed += $entrySize;
                if ($totalUncompressed > $maxUncompressed
                    || ($entrySize > 0 && $entrySize / max(1, $compressedSize) > $maxRatio)) {
                    throw InventoryImportException::for('unsafe_archive');
                }

                if (str_ends_with($lowerName, '.xml') || str_ends_with($lowerName, '.rels')) {
                    $content = $zip->getFromIndex($index, $entrySize + 1);
                    if ($content === false || strlen($content) !== $entrySize) {
                        throw InventoryImportException::for('unsafe_archive');
                    }
                    if (stripos($content, '<!DOCTYPE') !== false || stripos($content, '<!ENTITY') !== false) {
                        throw InventoryImportException::for('unsafe_archive');
                    }
                    if (str_ends_with($lowerName, '.rels') && preg_match('/TargetMode\s*=\s*["\']External["\']/i', $content) === 1) {
                        throw InventoryImportException::for('external_reference_not_allowed');
                    }
                    if ($lowerName === '[content_types].xml'
                        && preg_match('/macroEnabled|vbaProject/i', $content) === 1) {
                        throw InventoryImportException::for('macro_not_allowed');
                    }
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function assertSafeArchivePath(string $name): void
    {
        if ($name === ''
            || str_contains($name, "\0")
            || str_contains($name, '\\')
            || str_starts_with($name, '/')
            || preg_match('/\A[A-Za-z]:/', $name) === 1
            || in_array('..', explode('/', $name), true)) {
            throw InventoryImportException::for('unsafe_archive');
        }
    }
}

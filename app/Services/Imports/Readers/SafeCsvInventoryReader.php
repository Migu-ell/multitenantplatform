<?php

namespace App\Services\Imports\Readers;

use App\Exceptions\Imports\InventoryImportException;
use App\ValueObjects\Imports\InventoryImportSource;
use App\ValueObjects\Imports\TabularImportData;

final class SafeCsvInventoryReader
{
    public function __construct(private readonly string $configPrefix = 'imports.inventory') {}

    private function limit(string $key, int $default): int
    {
        return (int) config($this->configPrefix.'.'.$key, config('imports.inventory.'.$key, $default));
    }

    /** @return \Generator<int,array{headers:list<string|null>}|array{row:int,values:list<string|null>}> */
    public function stream(InventoryImportSource $source): \Generator
    {
        $this->assertFileSize($source->path);
        $handle = fopen($source->path, 'rb');
        if ($handle === false) {
            throw InventoryImportException::for('file_unreadable');
        }
        try {
            $lineNumber = 1;
            $headerRecord = $this->nextRecord($handle, true, $lineNumber);
            while ($headerRecord !== null && trim($headerRecord['contents']) === '') {
                $headerRecord = $this->nextRecord($handle, false, $lineNumber);
            }
            if ($headerRecord === null) {
                throw InventoryImportException::for('no_records');
            }
            $delimiter = $this->delimiter($headerRecord['contents']);
            $headers = $this->cells($headerRecord['contents'], $delimiter, true);
            yield ['headers' => $headers];
            $count = 0;
            while (($record = $this->nextRecord($handle, false, $lineNumber)) !== null) {
                if (trim($record['contents']) === '') {
                    continue;
                }
                $values = $this->cells($record['contents'], $delimiter, false);
                if (count($values) > count($headers)) {
                    throw InventoryImportException::for('invalid_csv');
                }
                $count++;
                if ($count > $this->limit('max_rows', 5_000)) {
                    throw InventoryImportException::for('record_limit');
                }
                yield ['row' => $record['row'], 'values' => array_pad($values, count($headers), null)];
            }
            if ($count === 0) {
                throw InventoryImportException::for('no_records');
            }
        } finally {
            fclose($handle);
        }
    }

    public function read(InventoryImportSource $source): TabularImportData
    {
        $this->assertFileSize($source->path);

        $handle = fopen($source->path, 'rb');
        if ($handle === false) {
            throw InventoryImportException::for('file_unreadable');
        }

        try {
            $records = [];
            $recordNumber = 0;
            $lineNumber = 1;

            while (($record = $this->nextRecord($handle, $recordNumber === 0, $lineNumber)) !== null) {
                $recordNumber++;
                if (trim($record['contents']) === '') {
                    continue;
                }

                $records[] = ['row' => $record['row'], 'record' => $record['contents']];
                if (count($records) > $this->limit('max_rows', 5_000) + 1) {
                    throw InventoryImportException::for('record_limit');
                }
            }

            if ($records === []) {
                throw InventoryImportException::for('no_records');
            }

            $delimiter = $this->delimiter($records[0]['record']);
            $headers = $this->cells($records[0]['record'], $delimiter, true);
            $rows = [];

            foreach (array_slice($records, 1) as $record) {
                $values = $this->cells($record['record'], $delimiter, false);
                if (count($values) > count($headers)) {
                    throw InventoryImportException::for('invalid_csv');
                }

                $rows[] = [
                    'row' => $record['row'],
                    'values' => array_pad($values, count($headers), null),
                ];
            }

            if ($rows === []) {
                throw InventoryImportException::for('no_records');
            }

            return new TabularImportData($headers, $rows);
        } finally {
            fclose($handle);
        }
    }

    private function assertFileSize(string $path): void
    {
        $size = filesize($path);
        if ($size === false) {
            throw InventoryImportException::for('file_unreadable');
        }

        if ($size > $this->limit('max_file_bytes', 10_485_760)) {
            throw InventoryImportException::for('file_too_large');
        }
    }

    /** @param resource $handle @return array{row: int, contents: string}|null */
    private function nextRecord($handle, bool $firstRecord, int &$lineNumber): ?array
    {
        $record = '';
        $quoted = false;
        $startLine = $lineNumber;
        $maximumBytes = $this->limit('max_line_bytes', 65_536);

        while (($character = fgetc($handle)) !== false) {
            if ($character === '"') {
                if ($quoted) {
                    $next = fgetc($handle);
                    if ($next === '"') {
                        $record .= '""';
                        if (strlen($record) > $maximumBytes) {
                            throw InventoryImportException::for('cell_limit');
                        }

                        continue;
                    }
                    if ($next !== false) {
                        fseek($handle, -1, SEEK_CUR);
                    }
                }

                $quoted = ! $quoted;
            }

            if (($character === "\n" || $character === "\r") && ! $quoted) {
                if ($character === "\r") {
                    $next = fgetc($handle);
                    if ($next !== "\n" && $next !== false) {
                        fseek($handle, -1, SEEK_CUR);
                    }
                }

                $lineNumber++;

                break;
            }

            $record .= $character;
            if (strlen($record) > $maximumBytes) {
                throw InventoryImportException::for('cell_limit');
            }
            if ($character === "\n") {
                $lineNumber++;
            }
        }

        if ($record === '' && feof($handle)) {
            return null;
        }
        if ($quoted) {
            throw InventoryImportException::for('invalid_csv');
        }

        if ($firstRecord) {
            $record = preg_replace('/\A\xEF\xBB\xBF/', '', $record) ?? $record;
        }
        if (str_contains($record, "\0") || ! mb_check_encoding($record, 'UTF-8')) {
            throw InventoryImportException::for('invalid_encoding');
        }

        return ['row' => $startLine, 'contents' => $record];
    }

    private function delimiter(string $header): string
    {
        $bestDelimiter = null;
        $bestColumns = 1;

        foreach ([',', ';', "\t"] as $delimiter) {
            $columns = count(str_getcsv($header, $delimiter, '"', ''));
            if ($columns > $bestColumns) {
                $bestDelimiter = $delimiter;
                $bestColumns = $columns;
            }
        }

        if ($bestDelimiter === null) {
            throw InventoryImportException::for('invalid_csv');
        }

        return $bestDelimiter;
    }

    /** @return list<string|null> */
    private function cells(string $record, string $delimiter, bool $header): array
    {
        $cells = str_getcsv($record, $delimiter, '"', '');
        if (count($cells) > $this->limit('max_columns', 32)) {
            throw InventoryImportException::for('column_limit');
        }

        $normalized = [];
        foreach ($cells as $cell) {
            if (mb_strlen($cell) > $this->limit('max_cell_characters', 4_096)) {
                throw InventoryImportException::for('cell_limit');
            }

            $trimmed = trim($cell);
            if (! $header && preg_match('/\A\s*[=+\-@]/u', $cell) === 1) {
                throw InventoryImportException::for('formula_not_allowed');
            }

            $normalized[] = $header ? $trimmed : ($trimmed === '' ? null : $trimmed);
        }

        return $normalized;
    }
}

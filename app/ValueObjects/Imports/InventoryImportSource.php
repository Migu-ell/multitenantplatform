<?php

namespace App\ValueObjects\Imports;

use App\Exceptions\Imports\InventoryImportException;
use Illuminate\Support\Str;

final readonly class InventoryImportSource
{
    public string $extension;

    public string $path;

    public function __construct(
        string $path,
        string $originalName,
        string $allowedRoot,
        public ?string $selectedWorksheet = null,
    ) {
        $this->extension = Str::lower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (! in_array($this->extension, ['csv', 'xlsx', 'sql', 'txt'], true)) {
            throw InventoryImportException::for('unsupported_format');
        }

        $root = realpath($allowedRoot);
        $resolved = realpath($path);
        if ($root === false || $resolved === false || ! is_dir($root)
            || is_link($allowedRoot) || is_link($path)
            || $this->providedPathContainsSymlink($path, $allowedRoot)
            || ! $this->isInsideRoot($resolved, $root)
        ) {
            throw InventoryImportException::for('source_not_allowed');
        }
        if (! is_file($resolved) || ! is_readable($resolved)) {
            throw InventoryImportException::for('file_unreadable');
        }

        $this->assertContentType($resolved);
        $this->path = $resolved;
    }

    private function isInsideRoot(string $path, string $root): bool
    {
        return $path !== $root && str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }

    private function providedPathContainsSymlink(string $path, string $allowedRoot): bool
    {
        $candidate = $path;
        $root = rtrim($allowedRoot, DIRECTORY_SEPARATOR);

        while ($candidate !== $root && dirname($candidate) !== $candidate) {
            if (is_link($candidate)) {
                return true;
            }

            $candidate = dirname($candidate);
        }

        return $candidate !== $root;
    }

    private function assertContentType(string $path): void
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! is_string($mime)) {
            throw InventoryImportException::for('file_unreadable');
        }

        if ($this->extension === 'xlsx') {
            if (! in_array($mime, [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
            ], true) || ! $this->hasXlsxSignature($path)) {
                throw InventoryImportException::for('content_type_mismatch');
            }

            return;
        }

        $allowedTextMimes = [
            'text/plain',
            'text/csv',
            'application/csv',
            'application/vnd.ms-excel',
        ];
        if (in_array($this->extension, ['sql', 'txt'], true)) {
            $allowedTextMimes[] = 'application/sql';
            $allowedTextMimes[] = 'application/x-sql';
        }

        if (! in_array($mime, $allowedTextMimes, true)) {
            throw InventoryImportException::for('content_type_mismatch');
        }

        $sample = file_get_contents($path, false, null, 0, 8_192);
        if ($sample === false || str_contains($sample, "\0") || ! mb_check_encoding($sample, 'UTF-8')) {
            throw InventoryImportException::for('invalid_encoding');
        }

        if (in_array($this->extension, ['sql', 'txt'], true)
            && preg_match('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?"(?:categories|products)"/i', $sample) !== 1
        ) {
            throw InventoryImportException::for('content_type_mismatch');
        }
    }

    private function hasXlsxSignature(string $path): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            $signature = fread($handle, 4);
        } finally {
            fclose($handle);
        }

        if ($signature !== "PK\x03\x04") {
            return false;
        }

        $archive = new \ZipArchive;
        if ($archive->open($path) !== true) {
            return false;
        }

        try {
            return $archive->locateName('[Content_Types].xml') !== false
                && $archive->locateName('xl/workbook.xml') !== false;
        } finally {
            $archive->close();
        }
    }
}

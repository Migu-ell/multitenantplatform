<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Exceptions\Imports\InventoryImportWorkflowException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class PrivateInventoryImportStorage
{
    public const DISK = 'local';

    public function sourcePath(string $batchId, string $extension): string
    {
        return "inventory-imports/{$batchId}/source.{$extension}";
    }

    public function stagedPath(string $batchId): string
    {
        return "inventory-imports/{$batchId}/staged.json";
    }

    public function reportPath(string $batchId): string
    {
        return "inventory-imports/{$batchId}/result.json";
    }

    public function root(): string
    {
        $root = Storage::disk(self::DISK)->path('');

        if (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root)) {
            throw InventoryImportWorkflowException::for('storage_failed');
        }

        return realpath($root) ?: $root;
    }

    public function absolutePath(string $path): string
    {
        return Storage::disk(self::DISK)->path($path);
    }

    public function putFileImmutable(string $path, string $source): string
    {
        $contents = file_get_contents($source);
        if ($contents === false) {
            throw InventoryImportWorkflowException::for('storage_failed');
        }

        return $this->putImmutable($path, $contents);
    }

    public function putImmutable(string $path, string $contents): string
    {
        $this->assertConfinedImportPath($path);
        $absolute = $this->absolutePath($path);
        $directory = dirname($absolute);

        if ((! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory))
            || is_link($directory)
        ) {
            throw InventoryImportWorkflowException::for('storage_failed');
        }

        $handle = @fopen($absolute, 'xb');
        if ($handle === false) {
            throw InventoryImportWorkflowException::for('storage_failed');
        }

        try {
            $offset = 0;
            $length = strlen($contents);
            while ($offset < $length) {
                $written = fwrite($handle, substr($contents, $offset));
                if ($written === false || $written === 0) {
                    throw InventoryImportWorkflowException::for('storage_failed');
                }
                $offset += $written;
            }

            if (! fflush($handle)) {
                throw InventoryImportWorkflowException::for('storage_failed');
            }
        } catch (Throwable $exception) {
            fclose($handle);
            @unlink($absolute);

            throw $exception;
        }

        fclose($handle);

        return hash('sha256', $contents);
    }

    public function putRecoverable(string $path, string $contents): string
    {
        $this->assertConfinedImportPath($path);
        $expectedHash = hash('sha256', $contents);
        $absolute = $this->absolutePath($path);

        if (is_file($absolute)) {
            $actualHash = hash_file('sha256', $absolute);
            if (is_string($actualHash) && hash_equals($expectedHash, $actualHash)) {
                return $expectedHash;
            }

            throw InventoryImportWorkflowException::for('storage_failed');
        }

        $directory = dirname($absolute);
        if ((! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory))
            || is_link($directory)
        ) {
            throw InventoryImportWorkflowException::for('storage_failed');
        }

        $temporary = $directory.'/.'.basename($absolute).'.'.Str::random(16).'.tmp';
        try {
            $this->writeNewFile($temporary, $contents);
            if (! @rename($temporary, $absolute)) {
                if (is_file($absolute)) {
                    $actualHash = hash_file('sha256', $absolute);
                    if (is_string($actualHash) && hash_equals($expectedHash, $actualHash)) {
                        return $expectedHash;
                    }
                }

                throw InventoryImportWorkflowException::for('storage_failed');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        return $expectedHash;
    }

    public function verifiedContents(string $path, string $expectedHash, string $failureCode): string
    {
        $this->assertConfinedImportPath($path);
        $absolute = $this->absolutePath($path);
        if (is_link($absolute) || ! is_file($absolute) || ! is_readable($absolute)) {
            throw InventoryImportWorkflowException::for($failureCode);
        }

        $actualHash = hash_file('sha256', $absolute);
        if (! is_string($actualHash)
            || strlen($expectedHash) !== 64
            || ! hash_equals($expectedHash, $actualHash)
        ) {
            throw InventoryImportWorkflowException::for($failureCode);
        }

        $contents = file_get_contents($absolute);
        if ($contents === false) {
            throw InventoryImportWorkflowException::for($failureCode);
        }

        return $contents;
    }

    public function deleteDirectory(string $batchId): void
    {
        if (! Str::isUuid($batchId)) {
            throw InventoryImportWorkflowException::for('storage_failed');
        }

        Storage::disk(self::DISK)->deleteDirectory("inventory-imports/{$batchId}");
    }

    public function deleteFile(string $path): void
    {
        $this->assertConfinedImportPath($path);
        Storage::disk(self::DISK)->delete($path);
    }

    public function deleteFileForBatch(string $batchId, string $path): void
    {
        if (! Str::isUuid($batchId)) {
            throw InventoryImportWorkflowException::for('storage_failed');
        }

        $this->assertConfinedImportPath($path);
        $prefix = "inventory-imports/{$batchId}/";
        if (! str_starts_with($path, $prefix)) {
            throw InventoryImportWorkflowException::for('storage_failed');
        }

        Storage::disk(self::DISK)->delete($path);
    }

    private function assertConfinedImportPath(string $path): void
    {
        if (preg_match(
            '/\Ainventory-imports\/([0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})\/(?:source\.[a-z0-9]+|staged\.json|result\.json)\z/i',
            $path,
            $match,
        ) !== 1 || ! Str::isUuid($match[1])) {
            throw InventoryImportWorkflowException::for('storage_failed');
        }
    }

    private function writeNewFile(string $absolute, string $contents): void
    {
        $handle = @fopen($absolute, 'xb');
        if ($handle === false) {
            throw InventoryImportWorkflowException::for('storage_failed');
        }

        try {
            $offset = 0;
            $length = strlen($contents);
            while ($offset < $length) {
                $written = fwrite($handle, substr($contents, $offset));
                if ($written === false || $written === 0) {
                    throw InventoryImportWorkflowException::for('storage_failed');
                }
                $offset += $written;
            }

            if (! fflush($handle)) {
                throw InventoryImportWorkflowException::for('storage_failed');
            }
        } catch (Throwable $exception) {
            fclose($handle);
            @unlink($absolute);

            throw $exception;
        }

        fclose($handle);
    }
}

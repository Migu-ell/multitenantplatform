<?php

declare(strict_types=1);

namespace App\Services\HistoricalImports;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class PrivateHistoricalImportStorage
{
    public function sourcePath(string $batchId, string $extension): string
    {
        $this->assertId($batchId);

        return "historical-imports/{$batchId}/source.{$extension}";
    }

    public function stagedPath(string $batchId): string
    {
        $this->assertId($batchId);

        return "historical-imports/{$batchId}/staged.json";
    }

    public function root(): string
    {
        $root = Storage::disk('local')->path('');
        if (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Private history storage is unavailable.');
        }

        return realpath($root) ?: $root;
    }

    public function absolutePath(string $path): string
    {
        $this->assertPath($path);
        $root = $this->root();
        $parts = explode('/', $path);
        $directory = $root;
        foreach (array_slice($parts, 0, -1) as $part) {
            $directory .= DIRECTORY_SEPARATOR.$part;
            if (is_link($directory)) {
                throw new RuntimeException('Private history storage is unavailable.');
            }
        }

        return $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    public function put(string $path, string $contents): string
    {
        $this->assertPath($path);
        $absolute = $this->absolutePath($path);
        $directory = dirname($absolute);
        if (strlen($contents) > $this->maximumBytes($path)
            || (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory))
            || is_link($directory) || file_exists($absolute)) {
            throw new RuntimeException('Private history storage is unavailable.');
        }
        $handle = @fopen($absolute, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Private history storage is unavailable.');
        }
        try {
            $offset = 0;
            while ($offset < strlen($contents)) {
                $written = fwrite($handle, substr($contents, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Private history storage failed.');
                }
                $offset += $written;
            }
            if (! fflush($handle)) {
                throw new RuntimeException('Private history storage failed.');
            }
        } catch (\Throwable $exception) {
            fclose($handle);
            @unlink($absolute);
            throw $exception;
        }
        fclose($handle);
        @chmod($absolute, 0600);

        return hash('sha256', $contents);
    }

    public function verified(string $path, string $hash): string
    {
        $this->assertPath($path);
        $absolute = $this->absolutePath($path);
        if (is_link($absolute) || ! is_file($absolute) || ! is_readable($absolute)
            || strlen($hash) !== 64 || filesize($absolute) > $this->maximumBytes($path)) {
            throw new RuntimeException('The import file changed or is unavailable.');
        }
        $data = file_get_contents($absolute);
        if (! is_string($data) || ! hash_equals($hash, hash('sha256', $data))) {
            throw new RuntimeException('The import file changed or is unavailable.');
        }

        return $data;
    }

    public function delete(string $path): void
    {
        $this->assertPath($path);
        $this->absolutePath($path);
        if (! Storage::disk('local')->delete($path)) {
            throw new RuntimeException('The private import file could not be removed.');
        }
    }

    private function maximumBytes(string $path): int
    {
        return str_ends_with($path, '/staged.json')
            ? 64 * 1024 * 1024
            : (int) config('imports.history.max_file_bytes', 10 * 1024 * 1024);
    }

    private function assertId(string $id): void
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Invalid import identifier.');
        }
    }

    private function assertPath(string $path): void
    {
        if (! preg_match('~\Ahistorical-imports/([0-9a-f-]{36})/(?:source\.(?:csv|xlsx|sql|txt)|staged\.json)\z~i', $path, $match)) {
            throw new RuntimeException('Invalid private import path.');
        }
        $this->assertId($match[1]);
    }
}

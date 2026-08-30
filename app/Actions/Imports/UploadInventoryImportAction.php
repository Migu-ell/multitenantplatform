<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Contracts\Imports\InventoryImportAdapter;
use App\Models\InventoryImportBatch;
use App\Models\User;
use App\Services\Imports\Adapters\CessnetSqlInventoryImportAdapter;
use App\Services\Imports\Adapters\CsvInventoryImportAdapter;
use App\Services\Imports\Adapters\XlsxInventoryImportAdapter;
use App\Services\Imports\InventoryImportAdapterRegistry;
use App\Services\Imports\InventoryImportSourceInspector;
use App\Services\Imports\PrivateInventoryImportStorage;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Throwable;

final class UploadInventoryImportAction
{
    public function __construct(
        private readonly InventoryImportAdapterRegistry $adapters,
        private readonly InventoryImportSourceInspector $inspector,
        private readonly PrivateInventoryImportStorage $storage,
    ) {}

    public function execute(UploadedFile $upload, User $actor, string $uploadToken): InventoryImportBatch
    {
        if (! tenancy()->initialized || tenant() === null || ! Str::isUuid($uploadToken)) {
            throw new \InvalidArgumentException('Inventory import upload context is invalid.');
        }

        $temporaryPath = $upload->getRealPath();
        if (! is_string($temporaryPath)) {
            throw new \RuntimeException('Inventory import upload could not be read.');
        }

        $originalFilename = $this->safeFilename($upload->getClientOriginalName());
        $temporarySource = new InventoryImportSource(
            $temporaryPath,
            $originalFilename,
            dirname($temporaryPath),
        );
        $adapterId = $this->adapterId($this->adapters->for($temporarySource));
        $sourceHash = hash_file('sha256', $temporarySource->path);
        if (! is_string($sourceHash)) {
            throw new \RuntimeException('Inventory import upload could not be verified.');
        }

        $fingerprint = hash('sha256', json_encode([
            'source_sha256' => $sourceHash,
            'adapter' => $adapterId,
            'adapter_version' => '1',
            'actor_id' => (string) $actor->getKey(),
            'upload_token' => $uploadToken,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $existing = InventoryImportBatch::query()
            ->where('idempotency_fingerprint', $fingerprint)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $batchId = (string) Str::uuid();
        $sourcePath = $this->storage->sourcePath($batchId, $temporarySource->extension);
        $storedHash = $this->storage->putFileImmutable($sourcePath, $temporarySource->path);
        if (! hash_equals($sourceHash, $storedHash)) {
            $this->storage->deleteDirectory($batchId);
            throw new \RuntimeException('Inventory import upload integrity check failed.');
        }

        $batch = new InventoryImportBatch([
            'actor_id' => $actor->getKey(),
            'adapter' => $adapterId,
            'adapter_version' => '1',
            'source_sha256' => $storedHash,
            'idempotency_fingerprint' => $fingerprint,
            'source_disk' => PrivateInventoryImportStorage::DISK,
            'source_path' => $sourcePath,
            'original_filename' => $originalFilename,
            'expires_at' => now()->addHours((int) config('imports.inventory.batch_ttl_hours', 24)),
        ]);
        $batch->setAttribute($batch->getKeyName(), $batchId);

        try {
            $batch->save();
            $inspection = $this->inspector->inspect($batch);
            if ($inspection['selected_worksheet'] !== null) {
                $batch->forceFill(['sheet_name' => $inspection['selected_worksheet']])->save();
            }

            return $batch->fresh();
        } catch (UniqueConstraintViolationException) {
            $this->storage->deleteDirectory($batchId);

            return InventoryImportBatch::query()
                ->where('idempotency_fingerprint', $fingerprint)
                ->firstOrFail();
        } catch (Throwable $exception) {
            $this->storage->deleteDirectory($batchId);
            if ($batch->exists) {
                $batch->delete();
            }

            throw $exception;
        }
    }

    private function adapterId(InventoryImportAdapter $adapter): string
    {
        return match ($adapter::class) {
            CsvInventoryImportAdapter::class => 'csv',
            XlsxInventoryImportAdapter::class => 'xlsx',
            CessnetSqlInventoryImportAdapter::class => 'cessnet_sql_v1',
            default => throw new \RuntimeException('Unsupported inventory import adapter.'),
        };
    }

    private function safeFilename(string $filename): string
    {
        $name = basename(str_replace('\\', '/', $filename));
        $name = preg_replace('/[^\pL\pN._ -]+/u', '_', $name) ?? 'inventory-import';

        return Str::limit(trim($name) ?: 'inventory-import', 255, '');
    }
}

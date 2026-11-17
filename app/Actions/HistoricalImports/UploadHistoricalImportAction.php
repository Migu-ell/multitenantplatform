<?php

declare(strict_types=1);

namespace App\Actions\HistoricalImports;

use App\Models\HistoricalImportBatch;
use App\Models\User;
use App\Services\HistoricalImports\HistoricalImportParser;
use App\Services\HistoricalImports\PrivateHistoricalImportStorage;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;

final class UploadHistoricalImportAction
{
    public function __construct(
        private readonly HistoricalImportParser $parser,
        private readonly PrivateHistoricalImportStorage $storage,
    ) {}

    public function execute(UploadedFile $file, User $actor, array $input): HistoricalImportBatch
    {
        if (! tenancy()->initialized || tenant() === null || $actor->role !== 'shop_admin' || ! $actor->is_active) {
            throw new RuntimeException('Historical import is unavailable.');
        }
        $bytes = $file->getSize();
        if (! is_int($bytes) || $bytes < 1 || $bytes > config('imports.history.max_file_bytes')) {
            throw new RuntimeException('The history file exceeds the supported size.');
        }
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $extension = Str::lower(pathinfo($name, PATHINFO_EXTENSION));
        $kind = (string) $input['kind'];
        if ($kind === 'repairs' && ! tenant()->fresh()->allowsRepairs()) {
            throw new RuntimeException('Repair history is not available on this plan.');
        }
        if (! in_array($extension, ['csv', 'xlsx', 'sql', 'txt'], true)
            || (in_array($extension, ['sql', 'txt'], true) && $kind !== 'sales')) {
            throw new RuntimeException('This history format is unsupported.');
        }
        $temporary = $file->getRealPath();
        if (! is_string($temporary)) {
            throw new RuntimeException('The history file could not be read.');
        }
        // This validates MIME, signature, encoding, containment and the fixed SQL family.
        new InventoryImportSource($temporary, $name, dirname($temporary));
        $id = (string) Str::uuid();
        $sourcePath = $this->storage->sourcePath($id, $extension);
        $contents = file_get_contents($temporary);
        if (! is_string($contents)) {
            throw new RuntimeException('The history file could not be read.');
        }
        $hash = $this->storage->put($sourcePath, $contents);
        $batch = new HistoricalImportBatch([
            'actor_id' => $actor->getKey(),
            'kind' => $kind,
            'format' => $extension,
            'source_system' => Str::lower(trim((string) (($input['source_system'] ?? '') ?: ($extension === 'sql' || $extension === 'txt' ? 'cessnet' : 'legacy')))),
            'timezone' => (string) $input['timezone'],
            'include_inventory' => $kind === 'sales' && in_array($extension, ['sql', 'txt'], true) && (bool) ($input['include_inventory'] ?? false),
            'source_sha256' => $hash,
            'source_path' => $sourcePath,
            'original_filename' => Str::limit(preg_replace('/[^\pL\pN._ -]+/u', '_', $name) ?: 'history', 255, ''),
            'expires_at' => now()->addHours((int) config('imports.history.batch_ttl_hours', 24)),
        ]);
        $batch->id = $id;
        try {
            $batch->save();
            $source = new InventoryImportSource($this->storage->absolutePath($sourcePath), $name, $this->storage->root());
            $this->parser->inspect($source, $kind);
        } catch (\Throwable $exception) {
            $this->storage->delete($sourcePath);
            if ($batch->exists) {
                $batch->delete();
            }
            throw $exception;
        }

        return $batch;
    }
}

<?php

declare(strict_types=1);

namespace App\Actions\HistoricalImports;

use App\Jobs\CommitHistoricalImport;
use App\Models\HistoricalImportBatch;
use App\Models\User;
use App\Services\HistoricalImports\PrivateHistoricalImportStorage;
use App\Support\Imports\InventoryImportQueueConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ConfirmHistoricalImportAction
{
    public function __construct(
        private readonly CommitHistoricalImportAction $commit,
        private readonly PrivateHistoricalImportStorage $storage,
    ) {}

    /** @return array{batch:HistoricalImportBatch,queued:bool} */
    public function execute(HistoricalImportBatch $batch, User $actor, int $version, string $confirmationToken): array
    {
        if (! tenancy()->initialized || tenant() === null || ! Gate::forUser($actor)->allows('update', $batch)
            || ! Str::isUuid($confirmationToken)) {
            throw new RuntimeException('Historical import confirmation is unavailable.');
        }
        if ($batch->kind === 'repairs' && ! tenant()->fresh()->allowsRepairs()) {
            throw new RuntimeException('Repair history is not available on this plan.');
        }
        $this->storage->verified((string) $batch->source_path, (string) $batch->source_sha256);
        $this->storage->verified((string) $batch->staged_path, (string) $batch->staged_sha256);
        $queued = (int) $batch->record_count > (int) config('imports.history.queue_threshold_records', 200);
        if ($queued) {
            InventoryImportQueueConfiguration::assertValid();
        }
        $batch = DB::connection('tenant')->transaction(function () use ($batch, $actor, $version, $queued, $confirmationToken): HistoricalImportBatch {
            $locked = HistoricalImportBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $currentActor = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
            if ($locked->status !== 'ready' || (int) $locked->version !== $version
                || $currentActor === null || ! $currentActor->is_active
                || ! Gate::forUser($currentActor)->allows('update', $locked)
                || ! is_string($locked->confirmation_token)
                || ! hash_equals($locked->confirmation_token, $confirmationToken)
                || $locked->expires_at?->isPast() || (int) ($locked->preview['error_count'] ?? 1) !== 0) {
                throw new RuntimeException('This historical import preview is stale or has unresolved issues.');
            }
            $locked->forceFill([
                'confirmer_id' => $currentActor->getKey(), 'confirmed_at' => now(),
                'status' => $queued ? 'queued' : 'ready',
                'dispatch_token' => $queued ? $confirmationToken : null,
                'dispatch_lease_expires_at' => $queued ? now()->addMinutes(10) : null,
                'version' => $version + 1,
            ])->save();

            return $locked->fresh();
        }, 3);

        if ($queued) {
            CommitHistoricalImport::dispatch((string) tenant()->getTenantKey(), $batch->id, $confirmationToken);
        } else {
            try {
                $batch = $this->commit->execute($batch->id);
            } catch (Throwable $exception) {
                HistoricalImportBatch::query()->whereKey($batch->id)->where('status', 'ready')
                    ->update(['status' => 'failed', 'safe_failure_code' => 'import_failed']);
                throw $exception;
            }
        }

        return compact('batch', 'queued');
    }
}

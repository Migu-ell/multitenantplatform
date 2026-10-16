<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\InventoryImportBatchStatus;
use App\Enums\InventoryImportDuplicateStrategy;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Models\InventoryImportBatch;
use App\Models\User;
use App\Support\Imports\InventoryImportQueueConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

final class ConfirmInventoryImportAction
{
    public function __construct(
        private readonly CommitInventoryImportAction $commit,
        private readonly DispatchInventoryImportAction $dispatch,
    ) {}

    /** @return array{batch: InventoryImportBatch, queued: bool} */
    public function execute(
        string $batchId,
        User $confirmer,
        ?InventoryImportDuplicateStrategy $strategy = null,
        ?int $expectedVersion = null,
        ?string $confirmationToken = null,
    ): array {
        if (! tenancy()->initialized || tenant() === null || ! Str::isUuid($batchId)) {
            throw InventoryImportWorkflowException::for('batch_not_found');
        }

        $confirmationToken ??= (string) Str::uuid();
        if (! Str::isUuid($confirmationToken)) {
            throw InventoryImportWorkflowException::for('stale_batch');
        }

        $claim = DB::connection('tenant')->transaction(function () use (
            $batchId,
            $confirmer,
            $strategy,
            $expectedVersion,
            $confirmationToken,
        ): array {
            $batch = InventoryImportBatch::query()->whereKey($batchId)->lockForUpdate()->first();
            if ($batch === null) {
                throw InventoryImportWorkflowException::for('batch_not_found');
            }

            $currentConfirmer = User::query()->whereKey($confirmer->getKey())->lockForUpdate()->first();
            if ($currentConfirmer === null || ! $currentConfirmer->is_active
                || ! Gate::forUser($currentConfirmer)->allows('update', $batch)
            ) {
                throw InventoryImportWorkflowException::for('import_failed');
            }

            if ($batch->status === InventoryImportBatchStatus::Completed) {
                return ['batch' => $batch, 'queued' => false, 'dispatch' => false, 'completed' => true];
            }
            if ($batch->status !== InventoryImportBatchStatus::Ready) {
                throw InventoryImportWorkflowException::for('invalid_state');
            }

            if ($batch->confirmed_at !== null) {
                if ($batch->confirmer_id === null) {
                    throw InventoryImportWorkflowException::for('approval_missing');
                }
                if (! is_string($batch->confirmation_token)
                    || ! hash_equals($batch->confirmation_token, $confirmationToken)
                    || (int) $batch->confirmer_id !== (int) $currentConfirmer->getKey()
                ) {
                    throw InventoryImportWorkflowException::for('stale_batch');
                }

                $queued = $batch->queued_at !== null;

                return [
                    'batch' => $batch,
                    'queued' => $queued,
                    'dispatch' => $queued,
                    'completed' => false,
                ];
            }

            if ($expectedVersion !== null && (int) $batch->version !== $expectedVersion) {
                throw InventoryImportWorkflowException::for('stale_batch');
            }

            $strategy ??= $batch->duplicate_strategy;
            $queued = (int) $batch->valid_rows > (int) config('imports.inventory.queue.threshold_rows', 500);
            if ($queued) {
                InventoryImportQueueConfiguration::assertValid();
            }
            $claimVersion = (int) $batch->version + 1;
            $batch->forceFill([
                'duplicate_strategy' => $strategy,
                'confirmed_at' => now(),
                'confirmer_id' => $currentConfirmer->getKey(),
                'confirmation_token' => $confirmationToken,
                'queued_at' => $queued ? now() : null,
                'dispatch_token' => null,
                'attempt_version' => $queued ? $claimVersion : null,
                'dispatch_state' => $queued ? 'queued' : null,
                'dispatch_attempts' => 0,
                'dispatch_last_attempt_at' => null,
                'dispatch_lease_expires_at' => null,
                'worker_acknowledged_at' => null,
                'queue_dispatched_at' => null,
                'version' => $claimVersion,
            ])->save();

            return [
                'batch' => $batch,
                'queued' => $queued,
                'dispatch' => $queued,
                'completed' => false,
            ];
        }, 3);

        if ($claim['completed']) {
            return ['batch' => $this->commit->execute($batchId), 'queued' => false];
        }

        if ($claim['queued']) {
            if ($claim['dispatch']) {
                $this->dispatch->execute($batchId);
            }

            return ['batch' => InventoryImportBatch::query()->findOrFail($batchId), 'queued' => true];
        }

        try {
            return ['batch' => $this->commit->execute($batchId), 'queued' => false];
        } catch (Throwable $exception) {
            $this->releaseClaim($batchId, $confirmationToken);

            throw $exception;
        }
    }

    private function releaseClaim(string $batchId, string $confirmationToken): void
    {
        DB::connection('tenant')->transaction(function () use ($batchId, $confirmationToken): void {
            $batch = InventoryImportBatch::query()->whereKey($batchId)->lockForUpdate()->first();
            if ($batch === null
                || $batch->status !== InventoryImportBatchStatus::Ready
                || ! is_string($batch->confirmation_token)
                || ! hash_equals($batch->confirmation_token, $confirmationToken)
            ) {
                return;
            }

            $batch->forceFill([
                'confirmed_at' => null,
                'confirmer_id' => null,
                'confirmation_token' => null,
                'queued_at' => null,
                'dispatch_token' => null,
                'attempt_version' => null,
                'dispatch_state' => null,
                'dispatch_attempts' => 0,
                'dispatch_last_attempt_at' => null,
                'dispatch_lease_expires_at' => null,
                'worker_acknowledged_at' => null,
                'queue_dispatched_at' => null,
                'version' => (int) $batch->version + 1,
            ])->save();
        }, 3);
    }
}

<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\InventoryImportBatchStatus;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Jobs\CommitInventoryImport;
use App\Models\InventoryImportBatch;
use App\Support\Imports\InventoryImportQueueConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class DispatchInventoryImportAction
{
    public function execute(string $batchId): bool
    {
        if (! tenancy()->initialized || tenant() === null || ! Str::isUuid($batchId)) {
            throw InventoryImportWorkflowException::for('batch_not_found');
        }

        InventoryImportQueueConfiguration::assertValid();

        $claim = DB::connection('tenant')->transaction(function () use ($batchId): ?array {
            $batch = InventoryImportBatch::query()->whereKey($batchId)->lockForUpdate()->first();
            if ($batch === null
                || $batch->status !== InventoryImportBatchStatus::Ready
                || $batch->confirmed_at === null
                || ! is_string($batch->confirmation_token)
                || ! is_int($batch->attempt_version)
                || $batch->queued_at === null
            ) {
                return null;
            }

            $eligible = $batch->dispatch_state === 'queued'
                || (in_array($batch->dispatch_state, ['dispatching', 'processing'], true)
                    && ($batch->dispatch_lease_expires_at === null
                        || $batch->dispatch_lease_expires_at->isPast()));
            if (! $eligible) {
                return null;
            }

            $dispatchToken = (string) Str::uuid();
            $batch->forceFill([
                'dispatch_token' => $dispatchToken,
                'dispatch_state' => 'dispatching',
                'dispatch_attempts' => (int) $batch->dispatch_attempts + 1,
                'dispatch_last_attempt_at' => now(),
                'dispatch_lease_expires_at' => now()->addSeconds(max(
                    30,
                    (int) config('imports.inventory.dispatch_lease_seconds', 600),
                )),
                'queue_dispatched_at' => null,
            ])->save();

            return [
                'attempt_token' => $batch->confirmation_token,
                'dispatch_token' => $dispatchToken,
                'attempt_version' => $batch->attempt_version,
                'strategy' => $batch->duplicate_strategy->value,
            ];
        }, 3);

        if ($claim === null) {
            return false;
        }

        try {
            dispatch(new CommitInventoryImport(
                (string) tenant()->getTenantKey(),
                $batchId,
                $claim['attempt_token'],
                $claim['dispatch_token'],
                $claim['attempt_version'],
                $claim['strategy'],
            ));
        } catch (Throwable $exception) {
            Log::warning('Inventory import outbox handoff was not confirmed.', [
                'tenant_id' => (string) tenant()->getTenantKey(),
                'batch_id' => $batchId,
                'error_code' => 'queue_dispatch_failed',
                'exception_type' => $exception::class,
            ]);

            // The durable outbox claim remains queued for lease-based recovery.
        }

        return true;
    }
}

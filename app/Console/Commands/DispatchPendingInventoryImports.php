<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Imports\DispatchInventoryImportAction;
use App\Enums\InventoryImportBatchStatus;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Models\InventoryImportBatch;
use App\Models\Tenant;
use App\Services\Imports\PrivateInventoryImportStorage;
use App\Services\Imports\TenantInventoryImportLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DispatchPendingInventoryImports extends Command
{
    protected $signature = 'imports:dispatch-pending';

    protected $description = 'Recover leased inventory import queue handoffs and interrupted validation';

    public function handle(
        DispatchInventoryImportAction $dispatch,
        TenantInventoryImportLock $lock,
        PrivateInventoryImportStorage $storage,
    ): int {
        $totals = ['tenants' => 0, 'dispatched' => 0, 'recovered' => 0, 'failed' => 0];
        tenancy()->end();

        Tenant::query()
            ->select('id')
            ->whereIn('status', ['active', 'inactive'])
            ->orderBy('id')
            ->chunkById(50, function ($tenants) use ($dispatch, $lock, $storage, &$totals): void {
                foreach ($tenants as $tenant) {
                    try {
                        $result = $tenant->run(
                            fn (): array => $this->dispatchForTenant($dispatch, $lock, $storage),
                        );
                        $totals['tenants']++;
                        $totals['dispatched'] += $result['dispatched'];
                        $totals['recovered'] += $result['recovered'];
                        $totals['failed'] += $result['failed'];
                    } catch (Throwable $exception) {
                        $totals['failed']++;
                        Log::warning('Pending inventory import dispatch failed for a tenant.', [
                            'tenant_id' => (string) $tenant->getTenantKey(),
                            'error_code' => 'pending_dispatch_failed',
                            'exception_type' => $exception::class,
                        ]);
                    } finally {
                        if (tenancy()->initialized) {
                            tenancy()->end();
                        }
                    }
                }
            }, 'id');

        $this->components->info(sprintf(
            'Pending inventory imports checked across %d tenants; %d queue handoff attempts started; %d validation leases recovered; %d failures.',
            $totals['tenants'],
            $totals['dispatched'],
            $totals['recovered'],
            $totals['failed'],
        ));

        return $totals['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{dispatched: int, recovered: int, failed: int} */
    private function dispatchForTenant(
        DispatchInventoryImportAction $dispatch,
        TenantInventoryImportLock $lock,
        PrivateInventoryImportStorage $storage,
    ): array {
        $totals = [
            'dispatched' => 0,
            'recovered' => $this->recoverExpiredValidationLeases($lock, $storage),
            'failed' => 0,
        ];
        $batchIds = InventoryImportBatch::query()
            ->where('status', InventoryImportBatchStatus::Ready->value)
            ->whereNotNull('confirmed_at')
            ->whereNotNull('confirmation_token')
            ->whereNotNull('queued_at')
            ->where(function ($query): void {
                $query->where('dispatch_state', 'queued')
                    ->orWhere(function ($query): void {
                        $query->whereIn('dispatch_state', ['dispatching', 'processing'])
                            ->where(function ($query): void {
                                $query->whereNull('dispatch_lease_expires_at')
                                    ->orWhere('dispatch_lease_expires_at', '<=', now());
                            });
                    });
            })
            ->orderBy('id')
            ->pluck('id');

        foreach ($batchIds as $batchId) {
            try {
                if ($dispatch->execute((string) $batchId)) {
                    $totals['dispatched']++;
                }
            } catch (Throwable $exception) {
                $totals['failed']++;
                Log::warning('Pending inventory import queue dispatch failed.', [
                    'tenant_id' => (string) tenant()->getTenantKey(),
                    'batch_id' => (string) $batchId,
                    'error_code' => 'queue_dispatch_failed',
                    'exception_type' => $exception::class,
                ]);
            }
        }

        return $totals;
    }

    private function recoverExpiredValidationLeases(
        TenantInventoryImportLock $lock,
        PrivateInventoryImportStorage $storage,
    ): int {
        $recovered = 0;
        $batchIds = InventoryImportBatch::query()
            ->where('status', InventoryImportBatchStatus::Validating->value)
            ->whereNotNull('validation_lease_expires_at')
            ->where('validation_lease_expires_at', '<=', now())
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderBy('id')
            ->pluck('id');

        foreach ($batchIds as $batchId) {
            try {
                $didRecover = $lock->runForBatch((string) $batchId, function () use ($batchId, $storage): bool {
                    return DB::connection('tenant')->transaction(function () use ($batchId, $storage): bool {
                        $batch = InventoryImportBatch::query()->whereKey($batchId)->lockForUpdate()->first();
                        if ($batch === null
                            || $batch->status !== InventoryImportBatchStatus::Validating
                            || $batch->validation_lease_expires_at === null
                            || $batch->validation_lease_expires_at->isFuture()
                            || $batch->expires_at?->isPast()
                        ) {
                            return false;
                        }

                        $storage->deleteFileForBatch(
                            (string) $batchId,
                            $storage->stagedPath((string) $batchId),
                        );
                        $batch->forceFill([
                            'status' => InventoryImportBatchStatus::Uploaded,
                            'staged_sha256' => null,
                            'staged_disk' => null,
                            'staged_path' => null,
                            'validated_at' => null,
                            'validation_lease_expires_at' => null,
                            'total_rows' => 0,
                            'valid_rows' => 0,
                            'invalid_rows' => 0,
                            'existing_sku_count' => 0,
                            'new_row_count' => 0,
                            'safe_failure_code' => 'validation_interrupted',
                            'version' => (int) $batch->version + 1,
                        ])->save();

                        return true;
                    }, 3);
                }, 0);

                $recovered += $didRecover ? 1 : 0;
            } catch (Throwable $exception) {
                if ($exception instanceof InventoryImportWorkflowException
                    && $exception->safeCode === 'lock_timeout'
                ) {
                    continue;
                }

                throw $exception;
            }
        }

        return $recovered;
    }
}

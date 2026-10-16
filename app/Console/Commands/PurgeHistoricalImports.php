<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HistoricalImportBatch;
use App\Models\Tenant;
use App\Services\HistoricalImports\PrivateHistoricalImportStorage;
use App\Services\Imports\TenantInventoryImportLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PurgeHistoricalImports extends Command
{
    protected $signature = 'history-imports:purge';

    protected $description = 'Remove expired private historical import source and staging files';

    public function handle(PrivateHistoricalImportStorage $storage, TenantInventoryImportLock $lock): int
    {
        tenancy()->end();
        $failures = 0;
        Tenant::query()->select('id')->whereIn('status', ['active', 'inactive'])->orderBy('id')
            ->chunkById(50, function ($tenants) use ($storage, $lock, &$failures): void {
                foreach ($tenants as $tenant) {
                    try {
                        $tenant->run(fn () => $lock->run(function () use ($storage): void {
                            HistoricalImportBatch::query()->where(function ($query): void {
                                $query->where(function ($query): void {
                                    $query->whereIn('status', ['uploaded', 'ready'])
                                        ->where('expires_at', '<', now());
                                })->orWhere(function ($query): void {
                                    $query->whereIn('status', ['completed', 'failed'])
                                        ->where('updated_at', '<', now()->subHours((int) config('imports.history.source_retention_hours', 24)));
                                });
                            })
                                ->where(function ($query): void {
                                    $query->whereNotNull('source_path')->orWhereNotNull('staged_path');
                                })
                                ->orderBy('id')->limit(100)->get()
                                ->each(function (HistoricalImportBatch $batch) use ($storage): void {
                                    if ($batch->source_path === null && $batch->staged_path === null) {
                                        return;
                                    }
                                    foreach (['source_path', 'staged_path'] as $field) {
                                        if (is_string($batch->{$field}) && $batch->{$field} !== '') {
                                            $storage->delete($batch->{$field});
                                            $batch->{$field} = null;
                                        }
                                    }
                                    if (in_array($batch->status, ['uploaded', 'ready'], true)) {
                                        $batch->status = 'failed';
                                        $batch->safe_failure_code = 'batch_expired';
                                    }
                                    $batch->save();
                                });
                        }));
                    } catch (Throwable $exception) {
                        $failures++;
                        Log::warning('Historical import file purge failed.', [
                            'tenant_id' => (string) $tenant->getTenantKey(),
                            'error_code' => 'history_purge_failed',
                            'exception_type' => $exception::class,
                        ]);
                    } finally {
                        if (tenancy()->initialized) {
                            tenancy()->end();
                        }
                    }
                }
            }, 'id');

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}

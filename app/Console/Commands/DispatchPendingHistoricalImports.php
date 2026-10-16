<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\CommitHistoricalImport;
use App\Models\HistoricalImportBatch;
use App\Models\Tenant;
use App\Support\Imports\InventoryImportQueueConfiguration;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DispatchPendingHistoricalImports extends Command
{
    protected $signature = 'history-imports:dispatch-pending';

    protected $description = 'Retry durable queued historical import dispatches';

    public function handle(): int
    {
        InventoryImportQueueConfiguration::assertValid();
        tenancy()->end();
        $failures = 0;
        Tenant::query()->select('id')->whereIn('status', ['active', 'inactive'])->orderBy('id')
            ->chunkById(50, function ($tenants) use (&$failures): void {
                foreach ($tenants as $tenant) {
                    try {
                        $tenant->run(function (): void {
                            HistoricalImportBatch::query()->where('status', 'queued')
                                ->whereNotNull('dispatch_token')
                                ->where('dispatch_lease_expires_at', '<=', now())
                                ->orderBy('id')->limit(50)->get()
                                ->each(function (HistoricalImportBatch $batch): void {
                                    if ($batch->expires_at?->isPast()) {
                                        $batch->forceFill(['status' => 'failed', 'safe_failure_code' => 'batch_expired'])->save();

                                        return;
                                    }
                                    $batch->forceFill(['dispatch_lease_expires_at' => now()->addMinutes(10)])->save();
                                    CommitHistoricalImport::dispatch((string) tenant()->getTenantKey(), $batch->id, $batch->dispatch_token);
                                });
                        });
                    } catch (Throwable $exception) {
                        $failures++;
                        Log::warning('Historical import dispatch recovery failed.', [
                            'tenant_id' => (string) $tenant->getTenantKey(),
                            'error_code' => 'history_dispatch_failed',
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

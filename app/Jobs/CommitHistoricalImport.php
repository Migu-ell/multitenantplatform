<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\HistoricalImports\CommitHistoricalImportAction;
use App\Models\HistoricalImportBatch;
use App\Support\Imports\InventoryImportQueueConfiguration;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class CommitHistoricalImport implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 75;

    public int $uniqueFor = 900;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $batchId,
        public readonly string $dispatchToken,
    ) {
        if ($tenantId === '' || ! Str::isUuid($batchId) || ! Str::isUuid($dispatchToken)) {
            throw new RuntimeException('Invalid historical import job identity.');
        }
        InventoryImportQueueConfiguration::assertValid();
        $this->onConnection((string) config('imports.inventory.queue.connection', 'redis'));
        $this->onQueue((string) config('imports.inventory.queue.queue', 'tenant'));
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->batchId.':'.$this->dispatchToken;
    }

    /** @return array<int,int> */
    public function backoff(): array
    {
        return [5, 20, 60];
    }

    public function handle(CommitHistoricalImportAction $commit): void
    {
        if (! $this->hasExpectedTenant()) {
            throw new RuntimeException('Historical import tenant context is unavailable.');
        }
        if (! tenant()->fresh()->allowsRepairs()) {
            $blocked = HistoricalImportBatch::query()->whereKey($this->batchId)
                ->where('kind', 'repairs')->where('status', 'queued')
                ->where('dispatch_token', $this->dispatchToken)->first();
            if ($blocked !== null) {
                HistoricalImportBatch::query()->whereKey($this->batchId)
                    ->where('status', 'queued')->where('dispatch_token', $this->dispatchToken)
                    ->increment('version', 1, [
                        'status' => 'ready', 'dispatch_token' => null, 'dispatch_lease_expires_at' => null,
                        'confirmed_at' => null, 'confirmer_id' => null,
                    ]);

                return;
            }
        }
        try {
            $commit->execute($this->batchId, $this->dispatchToken);
        } catch (Throwable $exception) {
            Log::error('Historical import commit failed.', [
                'tenant_id' => $this->tenantId, 'batch_id' => $this->batchId,
                'error_code' => 'history_commit_failed', 'exception_type' => $exception::class,
            ]);
            throw new RuntimeException('Historical import commit failed safely.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        if (! $this->hasExpectedTenant()) {
            return;
        }
        HistoricalImportBatch::query()->whereKey($this->batchId)
            ->where('status', 'queued')->where('dispatch_token', $this->dispatchToken)
            ->update(['status' => 'failed', 'safe_failure_code' => 'import_failed']);
    }

    private function hasExpectedTenant(): bool
    {
        return tenancy()->initialized && tenant() !== null
            && hash_equals($this->tenantId, (string) tenant()->getTenantKey());
    }
}

<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Imports\CommitInventoryImportAction;
use App\Enums\InventoryImportDuplicateStrategy;
use App\Support\Imports\InventoryImportQueueConfiguration;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class CommitInventoryImport implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TIMEOUT = 75;

    public int $tries = 3;

    public int $timeout = self::TIMEOUT;

    public int $uniqueFor = 900;

    public bool $failOnTimeout = false;

    public function __construct(
        public readonly string $batchId,
        public readonly string $attemptToken,
        public readonly string $dispatchToken,
        public readonly int $attemptVersion,
        public readonly string $duplicateStrategy,
    ) {
        if (! Str::isUuid($batchId)
            || ! Str::isUuid($attemptToken)
            || ! Str::isUuid($dispatchToken)
            || $attemptVersion < 1
            || InventoryImportDuplicateStrategy::tryFrom($duplicateStrategy) === null
        ) {
            throw new InvalidArgumentException('Inventory import job identity is invalid.');
        }

        InventoryImportQueueConfiguration::assertValid();
        $this->onConnection((string) config('imports.inventory.queue.connection', 'redis'));
        $this->onQueue((string) config('imports.inventory.queue.queue', 'tenant'));
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [5, 20, 60];
    }

    public function uniqueId(): string
    {
        return $this->batchId.':'.$this->dispatchToken;
    }

    public function handle(CommitInventoryImportAction $commit): void
    {
        InventoryImportQueueConfiguration::assertValid();
        $commit->execute(
            $this->batchId,
            $this->attemptToken,
            $this->dispatchToken,
            $this->attemptVersion,
            InventoryImportDuplicateStrategy::from($this->duplicateStrategy),
        );
    }

    public function failed(?Throwable $exception): void
    {
        try {
            app(CommitInventoryImportAction::class)->markTerminalFailure(
                $this->batchId,
                'import_failed',
                $this->attemptToken,
                $this->dispatchToken,
                $this->attemptVersion,
                InventoryImportDuplicateStrategy::from($this->duplicateStrategy),
            );
        } catch (Throwable) {
            // The original sanitized queue failure remains authoritative.
        }
    }
}

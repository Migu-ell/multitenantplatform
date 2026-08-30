<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Jobs\CommitInventoryImport;
use RuntimeException;

final class InventoryImportQueueConfiguration
{
    public static function assertValid(): void
    {
        $connection = (string) config('imports.inventory.queue.connection', 'redis');
        $retryAfter = (int) config("queue.connections.{$connection}.retry_after", 0);

        if ($connection === ''
            || $retryAfter <= CommitInventoryImport::TIMEOUT
            || (int) config('imports.inventory.queue.threshold_rows', 0) < 1
        ) {
            throw new RuntimeException('Inventory import queue configuration is unsafe.');
        }
    }
}

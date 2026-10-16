<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Jobs\CommitInventoryImport;
use RuntimeException;
use Stancl\Tenancy\Bootstrappers\QueueTenancyBootstrapper;

final class InventoryImportQueueConfiguration
{
    public static function assertValid(): void
    {
        $connection = (string) config('imports.inventory.queue.connection', 'redis');
        $configuration = config("queue.connections.{$connection}");
        $retryAfter = (int) config("queue.connections.{$connection}.retry_after", 0);

        if ($connection === ''
            || ! is_array($configuration)
            || ! in_array($configuration['driver'] ?? null, ['redis', 'database'], true)
            || (bool) ($configuration['central'] ?? false)
            || ! in_array(QueueTenancyBootstrapper::class, config('tenancy.bootstrappers', []), true)
            || $retryAfter <= CommitInventoryImport::TIMEOUT
            || (int) config('imports.inventory.queue.threshold_rows', 0) < 1
            || trim((string) config('imports.inventory.queue.queue', 'tenant')) === ''
        ) {
            throw new RuntimeException('Inventory import queue configuration is unsafe.');
        }

        $storageConnection = $configuration['connection'] ?? null;
        if ($configuration['driver'] === 'database'
            && ($storageConnection !== config('tenancy.database.central_connection')
                || $storageConnection === 'tenant')
        ) {
            throw new RuntimeException('Inventory import queue must use central database storage.');
        }
        if ($configuration['driver'] === 'redis'
            && (! is_string($storageConnection)
                || ! is_array(config("database.redis.{$storageConnection}"))
                || in_array($storageConnection, config('tenancy.redis.prefixed_connections', []), true))
        ) {
            throw new RuntimeException('Inventory import queue must use unprefixed Redis storage.');
        }
    }
}

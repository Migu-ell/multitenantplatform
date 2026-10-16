<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Jobs\ProvisionTenant;
use RuntimeException;

final class ProvisioningQueueConfiguration
{
    public static function assertValid(): void
    {
        $connection = config('queue.connections.central_database');
        $leaseSeconds = (int) config('tenancy.provisioning_lease_seconds');
        $retryAfter = is_array($connection)
            ? (int) ($connection['retry_after'] ?? 0)
            : 0;

        if (! is_array($connection)
            || ($connection['driver'] ?? null) !== 'database'
            || ($connection['connection'] ?? null) !== 'central'
            || ($connection['central'] ?? null) !== true
            || ($connection['table'] ?? null) !== 'jobs'
            || ($connection['queue'] ?? null) !== 'provisioning'
            || ($connection['after_commit'] ?? null) !== true
            || ProvisionTenant::TIMEOUT < 1
            || $leaseSeconds <= ProvisionTenant::TIMEOUT
            || $retryAfter <= $leaseSeconds
        ) {
            throw new RuntimeException('Provisioning queue configuration is unsafe.');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Enums\ProvisioningErrorCode;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class MySqlTenantProvisioningLock
{
    /**
     * This name is intentionally shared with the backup container.  Any code
     * that needs a tenant lock takes this lock first, then its tenant lock;
     * never reverse that order.
     */
    public const GLOBAL_LOCK_NAME = 'saas:lifecycle:global:v1';

    private ?Connection $globalConnection = null;

    private ?string $heldTenantLockName = null;

    public function run(Tenant $tenant, callable $callback): mixed
    {
        return $this->withGlobalLock(
            fn (): mixed => $this->withTenantLockWhileGlobalHeld($tenant, $callback),
        );
    }

    public function runUsingCentralAccount(Tenant $tenant, callable $callback): mixed
    {
        return $this->withGlobalLockOnConnection(
            fn (): mixed => $this->withTenantLockWhileGlobalHeld($tenant, $callback),
            'central',
        );
    }

    /** Hold the global lifecycle lock across a sequential tenant batch. */
    public function withGlobalLock(callable $callback): mixed
    {
        return $this->withGlobalLockOnConnection($callback, 'tenant_lifecycle_lock');
    }

    private function withGlobalLockOnConnection(callable $callback, string $connectionName): mixed
    {
        if ($this->globalConnection !== null) {
            // MySQL advisory locks are reentrant per session; reject nesting so
            // callers cannot accidentally imbalance RELEASE_LOCK calls.
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseLockTimeout);
        }

        $connection = $this->connection($connectionName);
        $this->acquire($connection, self::GLOBAL_LOCK_NAME);
        $this->globalConnection = $connection;

        $callbackResult = null;
        $callbackException = null;
        $releaseException = null;

        try {
            $callbackResult = $callback();
            $this->assertConnectionOwnsLock($connection, self::GLOBAL_LOCK_NAME);
        } catch (Throwable $exception) {
            $callbackException = $exception;
        }

        try {
            $this->release($connection, self::GLOBAL_LOCK_NAME);
        } catch (Throwable $exception) {
            $releaseException = $exception;
            $connectionDiscarded = false;
            try {
                DB::purge($connectionName);
                $connectionDiscarded = true;
            } catch (Throwable) {
            }

            try {
                Log::warning('Tenant provisioning lock release failed.', [
                    'lock' => 'global',
                    'exception_type' => $exception::class,
                    'connection_discarded' => $connectionDiscarded,
                ]);
            } catch (Throwable) {
                // Preserve the callback exception even when logging is unavailable.
            }
        }
        $this->globalConnection = null;

        if ($callbackException !== null) {
            throw $callbackException;
        }

        if ($releaseException !== null) {
            throw $releaseException;
        }

        return $callbackResult;
    }

    /**
     * Acquire exactly one tenant lock under an already-owned global lock.
     * This is intentionally separate from withGlobalLock() to make lock order
     * explicit for maintenance batches and to forbid inverse acquisition.
     */
    public function withTenantLockWhileGlobalHeld(Tenant $tenant, callable $callback): mixed
    {
        $connection = $this->globalConnection;
        if ($connection === null || $this->heldTenantLockName !== null) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseLockTimeout);
        }

        $tenantLockName = $this->lockName((string) $tenant->getTenantKey());
        $this->assertConnectionOwnsLock($connection, self::GLOBAL_LOCK_NAME);
        $this->acquire($connection, $tenantLockName);
        $this->heldTenantLockName = $tenantLockName;

        $result = null;
        $callbackException = null;
        $releaseException = null;
        try {
            $this->assertConnectionOwnsLock($connection, $tenantLockName);
            $result = $callback();
            $this->assertConnectionOwnsLock($connection, self::GLOBAL_LOCK_NAME);
            $this->assertConnectionOwnsLock($connection, $tenantLockName);
        } catch (Throwable $exception) {
            $callbackException = $exception;
        }

        try {
            // Tenant always releases before the surrounding global lock.
            $this->release($connection, $tenantLockName);
        } catch (Throwable $exception) {
            $releaseException = $exception;
            DB::purge($connection->getName());
        }
        $this->heldTenantLockName = null;

        if ($callbackException !== null) {
            throw $callbackException;
        }
        if ($releaseException !== null) {
            throw $releaseException;
        }

        return $result;
    }

    public function assertOwned(Tenant $tenant): void
    {
        $connection = $this->globalConnection;
        $tenantLockName = $this->lockName((string) $tenant->getTenantKey());
        if ($connection === null || ! hash_equals((string) $this->heldTenantLockName, $tenantLockName)) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseLockTimeout);
        }
        $this->assertConnectionOwnsLock($connection, self::GLOBAL_LOCK_NAME);
        $this->assertConnectionOwnsLock($connection, $tenantLockName);
    }

    private function acquire(Connection $connection, string $lockName): void
    {
        $result = $connection->selectOne(
            'SELECT GET_LOCK(?, ?) AS acquired',
            [$lockName, max(0, (int) config('tenancy.provisioning_lock_timeout', 10))],
        );

        if ((int) ($result->acquired ?? 0) !== 1) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseLockTimeout);
        }
    }

    private function assertConnectionOwnsLock(Connection $connection, string $lockName): void
    {
        try {
            $ownership = $connection->selectOne(
                'SELECT CONNECTION_ID() AS connection_id, IS_USED_LOCK(?) AS owner_id',
                [$lockName],
            );
        } catch (Throwable) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseLockTimeout);
        }

        if ($ownership === null
            || (string) ($ownership->connection_id ?? '') === ''
            || ! hash_equals(
                (string) $ownership->connection_id,
                (string) ($ownership->owner_id ?? ''),
            )
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseLockTimeout);
        }
    }

    private function release(Connection $connection, string $lockName): void
    {
        try {
            $released = $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        } catch (Throwable) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseLockTimeout);
        }

        if ((int) ($released->released ?? 0) !== 1) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseLockTimeout);
        }
    }

    private function lockName(string $tenantId): string
    {
        return 'tp:'.substr(hash('sha256', $tenantId), 0, 60);
    }

    private function connection(string $connectionName): Connection
    {
        $configuration = config("database.connections.{$connectionName}");
        if (! is_array($configuration)
            || ! is_string($configuration['host'] ?? null)
            || $configuration['host'] === ''
            || ! is_string($configuration['username'] ?? null)
            || $configuration['username'] === ''
            || ! is_string($configuration['password'] ?? null)
            || $configuration['password'] === ''
        ) {
            throw new TenantProvisioningException(
                ProvisioningErrorCode::DatabaseLockTimeout,
            );
        }

        $connection = DB::connection($connectionName);
        $connection->disableQueryLog();

        return $connection;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Exceptions\Imports\InventoryImportWorkflowException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class TenantInventoryImportLock
{
    public function run(callable $callback): mixed
    {
        if (! tenancy()->initialized || tenant() === null) {
            throw InventoryImportWorkflowException::for('tenant_context_missing');
        }

        $name = 'ii:'.substr(hash('sha256', (string) tenant()->getTenantKey()), 0, 60);

        return $this->runWithName($name, $callback);
    }

    public function runForBatch(string $batchId, callable $callback, ?int $timeoutSeconds = null): mixed
    {
        if (! tenancy()->initialized || tenant() === null) {
            throw InventoryImportWorkflowException::for('tenant_context_missing');
        }
        if (! Str::isUuid($batchId)) {
            throw InventoryImportWorkflowException::for('batch_not_found');
        }

        $name = 'iib:'.substr(hash('sha256', (string) tenant()->getTenantKey().'|'.$batchId), 0, 59);

        return $this->runWithName($name, $callback, $timeoutSeconds);
    }

    private function runWithName(string $name, callable $callback, ?int $timeoutSeconds = null): mixed
    {
        $connection = DB::connection('tenant');
        $result = $connection->selectOne(
            'SELECT GET_LOCK(?, ?) AS acquired',
            [$name, max(0, $timeoutSeconds ?? (int) config('imports.inventory.lock_timeout_seconds', 10))],
        );

        if ((int) ($result->acquired ?? 0) !== 1) {
            throw InventoryImportWorkflowException::for('lock_timeout');
        }

        $callbackResult = null;
        $callbackException = null;

        try {
            $callbackResult = $callback();
            $this->assertOwned($connection, $name);
        } catch (Throwable $exception) {
            $callbackException = $exception;
        }

        try {
            $released = $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
            if ((int) ($released->released ?? 0) !== 1) {
                throw InventoryImportWorkflowException::for('lock_timeout');
            }
        } catch (Throwable $releaseException) {
            DB::purge('tenant');
            $callbackException ??= $releaseException;
        }

        if ($callbackException !== null) {
            throw $callbackException;
        }

        return $callbackResult;
    }

    private function assertOwned(Connection $connection, string $name): void
    {
        $ownership = $connection->selectOne(
            'SELECT CONNECTION_ID() AS connection_id, IS_USED_LOCK(?) AS owner_id',
            [$name],
        );

        if ($ownership === null
            || (string) ($ownership->connection_id ?? '') === ''
            || ! hash_equals(
                (string) $ownership->connection_id,
                (string) ($ownership->owner_id ?? ''),
            )
        ) {
            throw InventoryImportWorkflowException::for('lock_timeout');
        }
    }
}

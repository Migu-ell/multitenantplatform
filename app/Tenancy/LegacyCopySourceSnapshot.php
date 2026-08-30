<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Enums\ProvisioningErrorCode;
use App\Exceptions\TenantProvisioningException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

final class LegacyCopySourceSnapshot
{
    public function run(callable $callback): mixed
    {
        $connectionName = config('tenancy.legacy_copy_source_connection');

        if (! is_string($connectionName)
            || ! hash_equals('legacy_copy_source', $connectionName)
            || ! is_array($configuration = config("database.connections.{$connectionName}"))
            || array_key_exists('url', $configuration)
            || ! $this->hasRequiredConfiguration($configuration)
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::CopyPreflightFailed);
        }

        DB::purge($connectionName);
        $connection = null;

        try {
            $connection = DB::connection($connectionName);
            $connection->disableQueryLog();
            $this->assertSourceTarget($connection);
            $this->assertSelectOnlyAccount($connection);
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $connection->statement('SET TRANSACTION READ ONLY');
            $connection->beginTransaction();

            $result = $callback($connectionName);
            $connection->commit();

            return $result;
        } catch (TenantProvisioningException $exception) {
            $this->rollbackBestEffort($connection);

            throw $exception;
        } catch (Throwable $exception) {
            $this->rollbackBestEffort($connection);

            throw new TenantProvisioningException(
                ProvisioningErrorCode::CopyPreflightFailed,
                $exception,
            );
        } finally {
            DB::purge($connectionName);
        }
    }

    private function assertSourceTarget(Connection $connection): void
    {
        $expectedDatabase = config('database.connections.central.database');
        $selected = $connection->selectOne('SELECT DATABASE() AS database_name');

        if ($connection->getDriverName() !== 'mysql'
            || ! is_string($expectedDatabase)
            || $expectedDatabase === ''
            || ! hash_equals($expectedDatabase, $connection->getDatabaseName())
            || ! hash_equals($expectedDatabase, (string) ($selected->database_name ?? ''))
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::CopyPreflightFailed);
        }
    }

    /** @param array<string, mixed> $configuration */
    private function hasRequiredConfiguration(array $configuration): bool
    {
        foreach (['host', 'database', 'username', 'password'] as $required) {
            if (! is_string($configuration[$required] ?? null)
                || trim((string) $configuration[$required]) === ''
            ) {
                return false;
            }
        }

        if (($configuration['driver'] ?? null) !== 'mysql') {
            return false;
        }

        if (app()->environment('testing')) {
            return true;
        }

        $centralUsername = config('database.connections.central.username');

        return ! is_string($centralUsername)
            || ! hash_equals($centralUsername, (string) $configuration['username']);
    }

    private function assertSelectOnlyAccount(Connection $connection): void
    {
        if (app()->environment('testing')) {
            return;
        }

        $database = preg_quote($connection->getDatabaseName(), '/');
        $foundSelect = false;

        foreach ($connection->select('SHOW GRANTS FOR CURRENT_USER') as $grantRow) {
            $grant = (string) array_values((array) $grantRow)[0];
            if (str_starts_with($grant, 'GRANT USAGE ON *.* TO ')) {
                continue;
            }

            if (preg_match(
                "/\\AGRANT (.+) ON `{$database}`\\.\\* TO /D",
                $grant,
                $matches,
            ) !== 1 || $foundSelect) {
                throw new TenantProvisioningException(
                    ProvisioningErrorCode::CopyPreflightFailed,
                );
            }

            $privileges = array_map('trim', explode(',', $matches[1]));
            sort($privileges);
            if ($privileges !== ['LOCK TABLES', 'SELECT']) {
                throw new TenantProvisioningException(
                    ProvisioningErrorCode::CopyPreflightFailed,
                );
            }

            $foundSelect = true;
        }

        if (! $foundSelect) {
            throw new TenantProvisioningException(
                ProvisioningErrorCode::CopyPreflightFailed,
            );
        }
    }

    private function rollbackBestEffort(?Connection $connection): void
    {
        if ($connection === null || $connection->transactionLevel() < 1) {
            return;
        }

        try {
            $connection->rollBack();
        } catch (Throwable) {
            DB::purge('legacy_copy_source');
        }
    }
}

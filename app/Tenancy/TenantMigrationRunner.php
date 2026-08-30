<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Enums\ProvisioningErrorCode;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

final class TenantMigrationRunner
{
    public function migrate(Tenant $tenant): void
    {
        $this->usingTenantMigrationConnection($tenant, function (string $connectionName): void {
            $exitCode = Artisan::call('migrate', [
                '--database' => $connectionName,
                '--path' => database_path('migrations/tenant'),
                '--realpath' => true,
                '--force' => true,
            ]);

            if ($exitCode !== 0) {
                throw new RuntimeException('Tenant migration command failed.');
            }
        }, ProvisioningErrorCode::MigrationFailed);
    }

    /** @return array{count: int, checksum: string, files: array<string, string>, schema_fingerprint: string} */
    public function verify(Tenant $tenant): array
    {
        return $this->usingTenantMigrationConnection(
            $tenant,
            fn (string $connectionName): array => $this->verifyConnection($connectionName),
            ProvisioningErrorCode::VerificationFailed,
        );
    }

    /** @return array{count: int, checksum: string, files: array<string, string>, schema_fingerprint: string} */
    public function verifyConnection(string $connectionName): array
    {
        $expected = $this->expectedEvidence();
        $expectedMigrations = collect(array_keys($expected['files']))
            ->sort()
            ->values();
        $connection = DB::connection($connectionName);
        $completedMigrations = $connection
            ->table('migrations')
            ->pluck('migration')
            ->sort()
            ->values();

        if ($expectedMigrations->all() !== $completedMigrations->all()) {
            throw new RuntimeException('Tenant migration verification failed.');
        }

        return [
            ...$expected,
            'schema_fingerprint' => $this->schemaFingerprint($connection),
        ];
    }

    /** @return array{count: int, checksum: string, files: array<string, string>} */
    public function expectedEvidence(): array
    {
        $files = collect(File::files(database_path('migrations/tenant')))
            ->mapWithKeys(fn (\SplFileInfo $file): array => [
                $file->getBasename('.php') => hash_file('sha256', $file->getRealPath()),
            ])
            ->sortKeys()
            ->all();

        return [
            'count' => count($files),
            'checksum' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)),
            'files' => $files,
        ];
    }

    /** @param array<string, int> $minimums */
    public function synchronizeAutoIncrement(Tenant $tenant, array $minimums): void
    {
        $this->usingTenantMigrationConnection($tenant, function (string $connectionName) use ($minimums): void {
            $connection = DB::connection($connectionName);

            foreach ($minimums as $table => $minimum) {
                if ($minimum < 1) {
                    throw new RuntimeException('Tenant AUTO_INCREMENT minimum is invalid.');
                }

                $connection->statement(
                    'ALTER TABLE '.MySqlTenantIdentifier::quoteIdentifier($table)
                    .' AUTO_INCREMENT = '.(int) $minimum,
                );
            }
        }, ProvisioningErrorCode::VerificationFailed);
    }

    public function inspectReadOnly(Tenant $tenant, callable $callback): mixed
    {
        return $this->usingTenantMigrationConnection(
            $tenant,
            function (string $connectionName) use ($callback): mixed {
                $connection = DB::connection($connectionName);
                $connection->statement('SET TRANSACTION READ ONLY');
                $connection->beginTransaction();
                $connectionId = (int) $connection->scalar('SELECT CONNECTION_ID()');

                try {
                    $result = $callback($connectionName);
                    if ((int) $connection->scalar('SELECT CONNECTION_ID()') !== $connectionId) {
                        throw new RuntimeException('Read-only tenant inspection changed sessions.');
                    }

                    $connection->commit();

                    return $result;
                } catch (Throwable $exception) {
                    if ($connection->transactionLevel() > 0) {
                        $connection->rollBack();
                    }

                    throw $exception;
                }
            },
            ProvisioningErrorCode::VerificationFailed,
        );
    }

    private function schemaFingerprint(Connection $connection): string
    {
        $database = $connection->getDatabaseName();
        $columns = $connection->select(
            <<<'SQL'
                SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE,
                    IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLLATION_NAME
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = ?
                ORDER BY TABLE_NAME, ORDINAL_POSITION
                SQL,
            [$database],
        );
        $foreignKeys = $connection->select(
            <<<'SQL'
                SELECT kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.COLUMN_NAME,
                    kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME,
                    rc.UPDATE_RULE, rc.DELETE_RULE
                FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE kcu
                INNER JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS rc
                    ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
                    AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
                    AND rc.TABLE_NAME = kcu.TABLE_NAME
                WHERE kcu.TABLE_SCHEMA = ? AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
                ORDER BY kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION
                SQL,
            [$database],
        );
        $indexes = $connection->select(
            <<<'SQL'
                SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX,
                    COLUMN_NAME, SUB_PART, INDEX_TYPE
                FROM INFORMATION_SCHEMA.STATISTICS
                WHERE TABLE_SCHEMA = ?
                ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX
                SQL,
            [$database],
        );

        return hash('sha256', json_encode([
            'columns' => array_map(fn (object $row): array => (array) $row, $columns),
            'foreign_keys' => array_map(fn (object $row): array => (array) $row, $foreignKeys),
            'indexes' => array_map(fn (object $row): array => (array) $row, $indexes),
        ], JSON_THROW_ON_ERROR));
    }

    private function usingTenantMigrationConnection(
        Tenant $tenant,
        callable $callback,
        ProvisioningErrorCode $errorCode,
    ): mixed {
        $database = MySqlTenantIdentifier::databaseNameFor($tenant);
        $connectionName = 'tenant_migration';
        $original = config("database.connections.{$connectionName}");

        if (! is_array($original)
            || ! is_string($original['username'] ?? null)
            || $original['username'] === ''
            || ! is_string($original['password'] ?? null)
            || $original['password'] === ''
        ) {
            throw new TenantProvisioningException($errorCode);
        }

        try {
            DB::purge($connectionName);
            $connection = $original;
            unset($connection['url']);
            $connection['database'] = $database;
            config()->set("database.connections.{$connectionName}", $connection);

            return $callback($connectionName);
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new TenantProvisioningException($errorCode, $exception);
        } finally {
            DB::purge($connectionName);
            config()->set("database.connections.{$connectionName}", $original);
        }
    }
}

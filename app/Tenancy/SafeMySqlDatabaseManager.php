<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use DomainException;
use RuntimeException;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\TenantDatabaseManagers\MySQLDatabaseManager;

final class SafeMySqlDatabaseManager extends MySQLDatabaseManager
{
    public function createDatabase(TenantWithDatabase $tenant): bool
    {
        $database = (string) $tenant->database()->getName();
        if (! $tenant instanceof Tenant
            || ! hash_equals(MySqlTenantIdentifier::databaseNameFor($tenant), (string) $database)
        ) {
            throw new DomainException('Tenant database name is not canonical.');
        }

        MySqlTenantIdentifier::assertDatabaseName($database);

        $charset = $this->mysqlToken((string) $this->database()->getConfig('charset'), 'charset');
        $collation = $this->mysqlToken((string) $this->database()->getConfig('collation'), 'collation');

        return $this->database()->statement(sprintf(
            'CREATE DATABASE %s CHARACTER SET %s COLLATE %s',
            MySqlTenantIdentifier::quoteIdentifier($database),
            MySqlTenantIdentifier::quoteIdentifier($charset),
            MySqlTenantIdentifier::quoteIdentifier($collation),
        ));
    }

    public function deleteDatabase(TenantWithDatabase $tenant): bool
    {
        throw new RuntimeException('Automated tenant database deletion is disabled.');
    }

    public function databaseExists(string $name): bool
    {
        MySqlTenantIdentifier::assertDatabaseName($name);

        return $this->database()->selectOne(
            'SELECT 1 FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ? LIMIT 1',
            [$name],
        ) !== null;
    }

    public function makeConnectionConfig(array $baseConfig, string $databaseName): array
    {
        MySqlTenantIdentifier::assertDatabaseName($databaseName);

        unset($baseConfig['url']);
        $baseConfig['database'] = $databaseName;

        return $baseConfig;
    }

    private function mysqlToken(string $token, string $name): string
    {
        if (preg_match('/\A[a-z0-9_]+\z/D', $token) !== 1) {
            throw new DomainException("Tenant database {$name} is invalid.");
        }

        return $token;
    }
}

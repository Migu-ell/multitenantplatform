<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Models\Tenant;
use DomainException;

final class MySqlTenantIdentifier
{
    private const PRODUCTION_DATABASE_PREFIX = 'tenant_';

    private const TEST_DATABASE_PREFIX = 'testing_';

    private const RUNTIME_USERNAME_PREFIX = 'tr_';

    private const MAX_DATABASE_NAME_LENGTH = 64;

    private const MAX_USERNAME_LENGTH = 32;

    public static function databaseNameFor(Tenant $tenant): string
    {
        if ((string) config('tenancy.database.suffix', '') !== '') {
            throw new DomainException('Tenant database suffix must be empty.');
        }

        $databaseName = self::databasePrefix().(string) $tenant->getTenantKey();

        self::assertDatabaseName($databaseName);

        return $databaseName;
    }

    public static function runtimeUsernameFor(Tenant $tenant): string
    {
        return self::runtimeUsernameForTenantId((string) $tenant->getTenantKey());
    }

    public static function runtimeUsernameForTenantId(string $tenantId): string
    {
        self::assertTenantId($tenantId);

        $username = self::RUNTIME_USERNAME_PREFIX.substr(hash('sha256', $tenantId), 0, 24);

        self::assertRuntimeUsername($username);

        return $username;
    }

    public static function assertDatabaseName(string $databaseName): void
    {
        $prefix = self::databasePrefix();

        if (! str_starts_with($databaseName, $prefix)
            || mb_strlen($databaseName) > self::MAX_DATABASE_NAME_LENGTH
            || preg_match('/\A[a-z0-9_-]+\z/D', $databaseName) !== 1
        ) {
            throw new DomainException('Tenant database name is invalid.');
        }

        self::assertTenantId(substr($databaseName, strlen($prefix)));
    }

    public static function assertRuntimeUsername(string $username): void
    {
        if (mb_strlen($username) > self::MAX_USERNAME_LENGTH
            || preg_match('/\Atr_[a-f0-9]{24}\z/D', $username) !== 1
        ) {
            throw new DomainException('Tenant runtime username is invalid.');
        }
    }

    public static function quoteIdentifier(string $identifier): string
    {
        if (preg_match('/\A[a-z0-9_-]+\z/D', $identifier) !== 1) {
            throw new DomainException('MySQL identifier is invalid.');
        }

        return '`'.$identifier.'`';
    }

    public static function quoteDatabaseGrantIdentifier(string $databaseName): string
    {
        self::assertDatabaseName($databaseName);

        return '`'.str_replace(
            ['\\', '_', '%'],
            ['\\\\', '\\_', '\\%'],
            $databaseName,
        ).'`';
    }

    private static function databasePrefix(): string
    {
        $prefix = (string) config('tenancy.database.prefix', self::PRODUCTION_DATABASE_PREFIX);

        if (app()->environment() === 'testing') {
            if ($prefix === self::TEST_DATABASE_PREFIX) {
                return $prefix;
            }

            throw new DomainException('Tenant database prefix is invalid.');
        }

        if ($prefix === self::PRODUCTION_DATABASE_PREFIX) {
            return $prefix;
        }

        throw new DomainException('Tenant database prefix is invalid.');
    }

    private static function assertTenantId(string $tenantId): void
    {
        if ($tenantId === '' || preg_match('/\A[a-z0-9][a-z0-9_-]*\z/D', $tenantId) !== 1) {
            throw new DomainException('Tenant identifier is invalid.');
        }
    }
}

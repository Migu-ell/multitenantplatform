<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Enums\ProvisioningErrorCode;
use App\Enums\TenantDatabaseOwnerKind;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Throwable;

final class TenantDatabaseOwnershipMarker
{
    public const TABLE = 'tenant_database_metadata';

    private const SINGLETON_ID = 1;

    public function create(
        ConnectionInterface $connection,
        Tenant $tenant,
        TenantDatabaseOwnerKind $ownerKind,
        string $ownerToken,
    ): void {
        [$databaseName, $tenantId] = $this->identity($tenant, $ownerToken);
        $qualifiedTable = $this->qualifiedTable($databaseName);

        try {
            $connection->statement(<<<SQL
                CREATE TABLE {$qualifiedTable} (
                    `singleton_id` TINYINT UNSIGNED NOT NULL,
                    `tenant_id` VARCHAR(64) NOT NULL,
                    `database_name` VARCHAR(64) NOT NULL,
                    `owner_type` VARCHAR(32) NOT NULL,
                    `owner_token` CHAR(36) NOT NULL,
                    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`singleton_id`),
                    CONSTRAINT `tenant_database_metadata_singleton` CHECK (`singleton_id` = 1)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);

            $connection->insert(
                "INSERT INTO {$qualifiedTable} (`singleton_id`, `tenant_id`, `database_name`, `owner_type`, `owner_token`) VALUES (?, ?, ?, ?, ?)",
                [self::SINGLETON_ID, $tenantId, $databaseName, $ownerKind->value, $ownerToken],
            );
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseMarkerWriteFailed, $exception);
        }
    }

    /**
     * @return array{tenant_id: string, database_name: string, owner_type: string, owner_token: string}|null
     */
    public function read(ConnectionInterface $connection, Tenant $tenant): ?array
    {
        $databaseName = MySqlTenantIdentifier::databaseNameFor($tenant);
        try {
            $tableExists = $connection->selectOne(
                'SELECT 1 AS present FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? LIMIT 1',
                [$databaseName, self::TABLE],
            );

            if ($tableExists === null) {
                return null;
            }

            $marker = $connection->selectOne(
                'SELECT `tenant_id`, `database_name`, `owner_type`, `owner_token` FROM '
                    .$this->qualifiedTable($databaseName).' WHERE `singleton_id` = ? LIMIT 1',
                [self::SINGLETON_ID],
            );
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseMarkerMismatch, $exception);
        }

        if ($marker === null) {
            return null;
        }

        return [
            'tenant_id' => (string) $marker->tenant_id,
            'database_name' => (string) $marker->database_name,
            'owner_type' => (string) $marker->owner_type,
            'owner_token' => (string) $marker->owner_token,
        ];
    }

    /**
     * @return array{tenant_id: string, database_name: string, owner_type: string, owner_token: string}
     */
    public function assertOwnedBy(
        ConnectionInterface $connection,
        Tenant $tenant,
        TenantDatabaseOwnerKind $ownerKind,
        string $ownerToken,
    ): array {
        [$databaseName, $tenantId] = $this->identity($tenant, $ownerToken);
        $marker = $this->read($connection, $tenant);

        if ($marker === null) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseExistsUnmarked);
        }

        if (! hash_equals($tenantId, $marker['tenant_id'])
            || ! hash_equals($databaseName, $marker['database_name'])
            || ! hash_equals($ownerKind->value, $marker['owner_type'])
            || ! hash_equals($ownerToken, $marker['owner_token'])
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseMarkerMismatch);
        }

        return $marker;
    }

    /** @return array{string, string} */
    private function identity(Tenant $tenant, string $ownerToken): array
    {
        $databaseName = MySqlTenantIdentifier::databaseNameFor($tenant);
        $tenantId = (string) $tenant->getTenantKey();

        if (! Str::isUuid($ownerToken)) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseMarkerMismatch);
        }

        return [$databaseName, $tenantId];
    }

    private function qualifiedTable(string $databaseName): string
    {
        return MySqlTenantIdentifier::quoteIdentifier($databaseName)
            .'.'.MySqlTenantIdentifier::quoteIdentifier(self::TABLE);
    }
}

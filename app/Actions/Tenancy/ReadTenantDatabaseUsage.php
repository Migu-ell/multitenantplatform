<?php

declare(strict_types=1);

namespace App\Actions\Tenancy;

use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\ScopedIssuedTenantConnection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Throwable;

final class ReadTenantDatabaseUsage
{
    public function __construct(
        private readonly AssessTenantRuntimeReadiness $runtimeReadiness,
        private readonly ScopedIssuedTenantConnection $issued,
    ) {}

    /** @return array{available: bool, bytes: ?int, measured_at: ?CarbonImmutable} */
    public function read(Tenant $tenant): array
    {
        $unavailable = ['available' => false, 'bytes' => null, 'measured_at' => null];

        try {
            if (! in_array($tenant->status, ['active', 'inactive'], true)
                || ! $this->runtimeReadiness->canActivate($tenant)) {
                return $unavailable;
            }

            $database = MySqlTenantIdentifier::databaseNameFor($tenant);
            $bytes = $this->issued->runForCompleted(
                $tenant,
                $tenant->currentProvisioningAttempt,
                $tenant->runtimeDatabaseCredential,
                function (string $name, Connection $connection) use ($database): ?int {
                    if ($connection->getDriverName() !== 'mysql') {
                        return null;
                    }

                    $connection->statement('SET SESSION information_schema_stats_expiry = 0');
                    $usage = $connection->table('information_schema.tables')
                        ->where('TABLE_SCHEMA', $database)
                        ->where('TABLE_TYPE', 'BASE TABLE')
                        ->selectRaw('COUNT(*) AS table_count, COUNT(DATA_LENGTH + INDEX_LENGTH) AS measured_tables, SUM(DATA_LENGTH + INDEX_LENGTH) AS bytes')
                        ->first();

                    return $usage !== null && $usage->bytes !== null && (int) $usage->table_count === (int) $usage->measured_tables
                        ? (int) $usage->bytes
                        : null;
                },
            );

            return $bytes === null ? $unavailable : [
                'available' => true,
                'bytes' => $bytes,
                'measured_at' => CarbonImmutable::now(),
            ];
        } catch (Throwable) {
            return $unavailable;
        }
    }
}

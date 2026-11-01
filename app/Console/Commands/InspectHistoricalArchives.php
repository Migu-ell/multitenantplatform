<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\HistoricalImports\InspectArchiveReconciliation;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\TenantDatabaseOwnershipMarker;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class InspectHistoricalArchives extends Command
{
    protected $signature = 'history-imports:inspect-archives
        {--tenant=* : Exact tenant IDs to inspect; required}';

    protected $description = 'Read-only aggregate archive reconciliation for explicitly named tenants';

    public function handle(TenantMigrationRunner $runner, InspectArchiveReconciliation $inspector): int
    {
        $tenantIds = $this->option('tenant');
        if (! is_array($tenantIds) || $tenantIds === [] || count($tenantIds) !== count(array_unique($tenantIds))) {
            $this->components->error('Explicit unique tenant IDs are required.');

            return self::FAILURE;
        }

        $results = [];
        try {
            foreach ($tenantIds as $tenantId) {
                if (! is_string($tenantId) || $tenantId === ''
                    || preg_match('/\A[a-z0-9][a-z0-9_-]*\z/D', $tenantId) !== 1) {
                    throw new RuntimeException('Invalid tenant ID.');
                }
                $tenant = Tenant::query()->find($tenantId);
                if ($tenant === null) {
                    throw new RuntimeException('Unknown tenant ID.');
                }
                $expectedDatabase = MySqlTenantIdentifier::databaseNameFor($tenant);
                $results[$tenantId] = $runner->inspectReadOnly($tenant, function (string $connectionName) use (
                    $tenant, $expectedDatabase, $inspector,
                ): array {
                    $connection = DB::connection($connectionName);
                    if ($connection->getDatabaseName() !== $expectedDatabase
                        || $connection->getDatabaseName() === DB::connection('central')->getDatabaseName()) {
                        throw new RuntimeException('Tenant archive inspection target mismatch.');
                    }
                    $marker = app(TenantDatabaseOwnershipMarker::class)->read($connection, $tenant);
                    if ($marker === null || $marker['tenant_id'] !== (string) $tenant->getTenantKey()
                        || $marker['database_name'] !== $expectedDatabase) {
                        throw new RuntimeException('Tenant archive inspection ownership mismatch.');
                    }

                    return $inspector->execute($connection);
                });
            }
        } catch (Throwable) {
            $this->components->error('Archive inspection failed; no result was published.');

            return self::FAILURE;
        }

        $this->line(json_encode(['tenants' => $results], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}

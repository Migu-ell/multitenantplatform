<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SeederConnectionGuard
{
    public static function assertCentral(): void
    {
        if (tenancy()->initialized) {
            throw new RuntimeException(
                'SEEDER_CENTRAL_CONTEXT_REQUIRED: central seeders cannot run while tenancy is initialized.'
            );
        }

        $connection = DB::connection('central');
        $expectedDatabase = (string) config('database.connections.central.database');

        if (! MySqlConnectionTarget::matches($connection, 'central', $expectedDatabase)) {
            throw new RuntimeException(
                'SEEDER_CENTRAL_DATABASE_MISMATCH: central seeder connection is not canonical.'
            );
        }
    }

    public static function assertTenant(): Tenant
    {
        if (! tenancy()->initialized) {
            throw new RuntimeException(
                'SEEDER_TENANT_CONTEXT_REQUIRED: tenant seeders require initialized tenancy.'
            );
        }

        $tenant = tenant();

        if (! $tenant instanceof Tenant) {
            throw new RuntimeException(
                'SEEDER_TENANT_CONTEXT_MISMATCH: initialized tenant model is not canonical.'
            );
        }

        $expectedDatabase = MySqlTenantIdentifier::databaseNameFor($tenant);
        $connection = DB::connection('tenant');

        if (! MySqlConnectionTarget::matches($connection, 'tenant', $expectedDatabase)) {
            throw new RuntimeException(
                'SEEDER_TENANT_DATABASE_MISMATCH: tenant seeder connection is not canonical.'
            );
        }

        return $tenant;
    }
}

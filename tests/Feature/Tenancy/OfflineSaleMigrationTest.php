<?php

use App\Models\Sale;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

test('offline sale metadata migration rolls back when no synchronized operations exist', function (): void {
    [$tenant] = provisionTestTenant(
        offlineMigrationTenantId('empty'),
        offlineMigrationDomain('empty'),
    );

    usingOfflineMigrationConnection($tenant, function (): void {
        $migration = require database_path(
            'migrations/tenant/2026_08_03_000000_add_offline_sync_metadata_to_sales_table.php',
        );

        $migration->down();

        expect(Schema::hasColumn('sales', 'client_operation_id'))->toBeFalse()
            ->and(Schema::hasColumn('sales', 'client_payload_hash'))->toBeFalse();

        $migration->up();

        expect(Schema::hasColumn('sales', 'client_operation_id'))->toBeTrue()
            ->and(Schema::hasColumn('sales', 'client_payload_hash'))->toBeTrue();
    });
});

test('offline sale metadata migration refuses rollback after an operation has synchronized', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        offlineMigrationTenantId('guarded'),
        offlineMigrationDomain('guarded'),
    );
    initializeTestTenant($tenant);

    Sale::query()->create([
        'cashier_id' => $admin->getKey(),
        'subtotal' => '10.00',
        'discount_amount' => '0.00',
        'vat_amount' => '1.20',
        'total_amount' => '11.20',
        'amount_paid' => '20.00',
        'change_amount' => '8.80',
        'payment_method' => 'cash',
        'client_operation_id' => (string) Str::uuid(),
        'client_payload_hash' => hash('sha256', 'offline-migration-guard'),
    ]);

    usingOfflineMigrationConnection($tenant, function (): void {
        $migration = require database_path(
            'migrations/tenant/2026_08_03_000000_add_offline_sync_metadata_to_sales_table.php',
        );

        expect(fn () => $migration->down())->toThrow(
            RuntimeException::class,
            'Cannot roll back offline sale idempotency metadata while synchronized offline sales exist.',
        );

        expect(Schema::hasColumn('sales', 'client_operation_id'))->toBeTrue()
            ->and(Schema::hasColumn('sales', 'client_payload_hash'))->toBeTrue();
    });
});

function usingOfflineMigrationConnection(Tenant $tenant, callable $callback): mixed
{
    $connectionName = 'tenant_migration';
    $originalConnection = config("database.connections.{$connectionName}");
    $originalDefault = DB::getDefaultConnection();
    $connection = $originalConnection;
    unset($connection['url']);
    $connection['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);

    try {
        DB::purge($connectionName);
        config()->set("database.connections.{$connectionName}", $connection);
        DB::setDefaultConnection($connectionName);

        return $callback();
    } finally {
        DB::setDefaultConnection($originalDefault);
        DB::purge($connectionName);
        config()->set("database.connections.{$connectionName}", $originalConnection);
    }
}

function offlineMigrationTenantId(string $purpose): string
{
    return 'offline_migration_'.$purpose.'_'.Str::lower(Str::random(8));
}

function offlineMigrationDomain(string $purpose): string
{
    return 'offline-migration-'.$purpose.'-'.Str::lower(Str::random(8)).'.test';
}

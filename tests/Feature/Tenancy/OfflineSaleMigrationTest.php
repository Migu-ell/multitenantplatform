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

test('sale time migration preserves historical sales through an unused-column rollback', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        offlineMigrationTenantId('time-legacy'),
        offlineMigrationDomain('time-legacy'),
    );
    initializeTestTenant($tenant);
    $sale = Sale::query()->create(offlineTimeMigrationSaleAttributes($admin->id));

    usingOfflineMigrationConnection($tenant, function () use ($sale): void {
        $migration = require database_path('migrations/tenant/2026_09_30_045312_add_occurred_at_to_sales_table.php');
        $migration->down();
        expect(Schema::hasColumn('sales', 'occurred_at'))->toBeFalse()
            ->and(DB::table('sales')->where('id', $sale->id)->value('total_amount'))->toBe('11.20');
        $migration->up();
        $preserved = DB::table('sales')->where('id', $sale->id)->first();
        expect(Schema::hasColumn('sales', 'occurred_at'))->toBeTrue()
            ->and($preserved->occurred_at)->toBeNull()
            ->and($preserved->created_at)->toBe($sale->created_at->format('Y-m-d H:i:s'));
    });
});

test('sale time migration refuses rollback after a checkout time has been recorded', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        offlineMigrationTenantId('time-guarded'),
        offlineMigrationDomain('time-guarded'),
    );
    initializeTestTenant($tenant);
    $sale = Sale::query()->create(array_replace(offlineTimeMigrationSaleAttributes($admin->id), [
        'occurred_at' => now()->toImmutable()->subDay()->setMilliseconds(123),
    ]));
    $storedTime = $sale->fresh()->getRawOriginal('occurred_at');

    usingOfflineMigrationConnection($tenant, function () use ($sale, $storedTime): void {
        $migration = require database_path('migrations/tenant/2026_09_30_045312_add_occurred_at_to_sales_table.php');
        expect(fn () => $migration->down())->toThrow(
            RuntimeException::class,
            'Cannot roll back sale occurrence times while timestamped sales exist.',
        );
        expect(Schema::hasColumn('sales', 'occurred_at'))->toBeTrue()
            ->and(DB::table('sales')->where('id', $sale->id)->value('occurred_at'))->toBe($storedTime);
    });
});

function offlineTimeMigrationSaleAttributes(int $cashierId): array
{
    return [
        'cashier_id' => $cashierId,
        'subtotal' => '10.00',
        'discount_amount' => '0.00',
        'vat_amount' => '1.20',
        'total_amount' => '11.20',
        'amount_paid' => '20.00',
        'change_amount' => '8.80',
        'payment_method' => 'cash',
    ];
}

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

<?php

use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\SafeMySqlDatabaseManager;
use Database\Seeders\CentralDatabaseSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSalesSeeder;
use Database\Seeders\InitialDataSeeder;
use Database\Seeders\TenantDatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config()->set('app.super_admin', [
        'name' => 'Boundary Central Admin',
        'email' => 'boundary-central@example.test',
        'password' => 'central-password',
    ]);
});

test('tenant database seeder fails without initialized tenant context', function (): void {
    expect(fn () => (new TenantDatabaseSeeder)->run())
        ->toThrow(RuntimeException::class, 'SEEDER_TENANT_CONTEXT_REQUIRED');
});

test('tenant database seeder rejects a connection for a different tenant database', function (): void {
    [$tenant] = provisionTestTenant('seed-tenant-mismatch', 'seed-tenant-mismatch.test');
    initializeTestTenant($tenant);
    $connection = DB::connection('tenant');
    $expectedDatabase = $connection->getDatabaseName();
    $connection->setDatabaseName('testing_some_other_tenant');

    try {
        expect(fn () => (new TenantDatabaseSeeder)->run())
            ->toThrow(RuntimeException::class, 'SEEDER_TENANT_DATABASE_MISMATCH')
            ->and(fn () => (new DemoSalesSeeder)->run())
            ->toThrow(RuntimeException::class, 'SEEDER_TENANT_DATABASE_MISMATCH');
    } finally {
        $connection->setDatabaseName($expectedDatabase);
    }
});

test('demo sales seeder is prohibited outside local and testing', function (): void {
    $originalEnvironment = app()->environment();
    app()->detectEnvironment(static fn (): string => 'production');

    try {
        expect(fn () => (new DemoSalesSeeder)->run())
            ->toThrow(RuntimeException::class, 'restricted to local and testing');
    } finally {
        app()->detectEnvironment(static fn (): string => $originalEnvironment);
    }
});

test('central seeders fail inside initialized tenant context', function (): void {
    [$tenant] = provisionTestTenant('seed-central-guard', 'seed-central-guard.test');
    initializeTestTenant($tenant);

    expect(fn () => (new CentralDatabaseSeeder)->run())
        ->toThrow(RuntimeException::class, 'SEEDER_CENTRAL_CONTEXT_REQUIRED');
});

test('database seeder writes the central super administrator only to central', function (): void {
    [$tenant] = provisionTestTenant('seed-central-only', 'seed-central-only.test');
    initializeTestTenant($tenant);
    $tenantUserCount = User::query()->count();
    tenancy()->end();

    expect(Artisan::call('db:seed', [
        '--class' => DatabaseSeeder::class,
        '--database' => 'central',
        '--force' => true,
    ]))->toBe(0);

    $centralAdmin = CentralUser::query()
        ->where('email', 'boundary-central@example.test')
        ->sole();

    expect($centralAdmin->role)->toBe('super_admin');

    initializeTestTenant($tenant);

    expect(User::query()->count())->toBe($tenantUserCount)
        ->and(User::query()->where('email', 'boundary-central@example.test')->exists())->toBeFalse();
});

test('configured tenants seed never creates or changes a central super administrator', function (): void {
    [$tenant] = provisionTestTenant('seed-tenant-only', 'seed-tenant-only.test');
    tenancy()->end();
    $centralBefore = CentralUser::query()->get()->map->getAttributes()->all();

    expect(Artisan::call('tenants:seed', [
        '--tenants' => [$tenant->getTenantKey()],
        '--force' => true,
    ]))->toBe(0);

    expect(CentralUser::query()->get()->map->getAttributes()->all())->toBe($centralBefore)
        ->and(CentralUser::query()->where('email', 'boundary-central@example.test')->exists())->toBeFalse();
});

test('explicit central seeder through tenants seed fails closed', function (): void {
    [$tenant] = provisionTestTenant('seed-explicit-central', 'seed-explicit-central.test');
    tenancy()->end();

    expect(fn () => Artisan::call('tenants:seed', [
        '--tenants' => [$tenant->getTenantKey()],
        '--class' => CentralDatabaseSeeder::class,
        '--force' => true,
    ]))->toThrow(RuntimeException::class, 'SEEDER_CENTRAL_CONTEXT_REQUIRED');

    expect(CentralUser::query()->where('email', 'boundary-central@example.test')->exists())->toBeFalse();
});

test('central seeder rejects a noncanonical configured central database', function (): void {
    $expectedDatabase = config('database.connections.central.database');
    CentralUser::query()->count();
    config()->set('database.connections.central.database', 'not_the_connected_database');

    try {
        expect(fn () => (new InitialDataSeeder)->run())
            ->toThrow(RuntimeException::class, 'SEEDER_CENTRAL_DATABASE_MISMATCH');
    } finally {
        config()->set('database.connections.central.database', $expectedDatabase);
    }
});

test('central seeder rejects a live session switched to another database without writing', function (): void {
    assertDestructiveTestEnvironment();
    $tenantId = 'seeder-live-guard';
    $tenant = new Tenant(['id' => $tenantId]);
    $databaseName = MySqlTenantIdentifier::databaseNameFor($tenant);
    $quotedDatabase = quoteTestTenantDatabase($databaseName);
    $provisioner = DB::connection('tenant_provisioner');
    $manager = app(SafeMySqlDatabaseManager::class);
    $manager->setConnection('tenant_provisioner');
    $provisioner->statement("DROP DATABASE IF EXISTS {$quotedDatabase}");
    $manager->createDatabase($tenant);
    $GLOBALS['provisioned_test_tenant_databases'][$tenantId] = true;

    $central = DB::connection('central');
    $centralDatabase = $central->selectOne('SELECT DATABASE() AS database_name')->database_name;
    $quotedCentral = MySqlTenantIdentifier::quoteIdentifier((string) $centralDatabase);
    $provisioner->statement(
        "CREATE TABLE {$quotedDatabase}.`users` LIKE {$quotedCentral}.`users`"
    );
    $central->statement("USE {$quotedDatabase}");

    try {
        expect(fn () => (new InitialDataSeeder)->run())
            ->toThrow(RuntimeException::class, 'SEEDER_CENTRAL_DATABASE_MISMATCH');

        $count = $provisioner->selectOne(
            "SELECT COUNT(*) AS aggregate FROM {$quotedDatabase}.`users`"
        );

        expect((int) $count->aggregate)->toBe(0);
    } finally {
        $central->statement("USE {$quotedCentral}");
    }
});

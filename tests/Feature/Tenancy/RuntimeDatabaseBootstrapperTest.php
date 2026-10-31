<?php

use App\Models\Tenant;
use App\Tenancy\RuntimeDatabaseTenancyBootstrapper;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Stancl\Tenancy\Database\DatabaseManager;

test('local bootstrap probes the issued connection instead of the credentialless template', function (): void {
    $originalEnvironment = app()->environment();
    $originalPrefix = config('tenancy.database.prefix');
    $tenant = new Tenant(['id' => 'bootstrap-unit']);
    $manager = Mockery::mock(DatabaseManager::class);
    $manager->shouldReceive('connectToTenant')->once()->with($tenant);
    $manager->shouldReceive('reconnectToCentral')->once();
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getName')->once()->andReturn('tenant');
    $connection->shouldReceive('getDatabaseName')->once()->andReturn('tenant_bootstrap-unit');
    $connection->shouldReceive('selectOne')->once()->with('SELECT DATABASE() AS database_name')
        ->andReturn((object) ['database_name' => 'tenant_bootstrap-unit']);
    DB::shouldReceive('connection')->once()->with('tenant')->andReturn($connection);

    try {
        app()->instance('env', 'local');
        config()->set('tenancy.database.prefix', 'tenant_');
        $bootstrapper = new RuntimeDatabaseTenancyBootstrapper($manager);
        $bootstrapper->bootstrap($tenant);
        $bootstrapper->revert();
        expect(config('database.connections.tenant_template.username'))->toBeNull()
            ->and(config('database.connections.tenant_template.password'))->toBeNull();
    } finally {
        app()->instance('env', $originalEnvironment);
        config()->set('tenancy.database.prefix', $originalPrefix);
    }
});

test('runtime bootstrap rejects a wrong selected database and restores central context', function (): void {
    $tenant = new Tenant(['id' => 'bootstrap-unit']);
    $manager = Mockery::mock(DatabaseManager::class);
    $manager->shouldReceive('connectToTenant')->once()->with($tenant);
    $manager->shouldReceive('reconnectToCentral')->once();
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getName')->once()->andReturn('tenant');
    $connection->shouldReceive('getDatabaseName')->once()->andReturn('testing_bootstrap-unit');
    $connection->shouldReceive('selectOne')->once()->with('SELECT DATABASE() AS database_name')
        ->andReturn((object) ['database_name' => 'testing_another-tenant']);
    DB::shouldReceive('connection')->once()->with('tenant')->andReturn($connection);

    expect(fn () => (new RuntimeDatabaseTenancyBootstrapper($manager))->bootstrap($tenant))
        ->toThrow(DomainException::class, 'not canonical');
});

<?php

use App\Models\TenantSchemaDeployment;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\DB;

afterEach(function (): void {
    app(MaintenanceMode::class)->deactivate();
});

test('tenant schema deployment requires maintenance mode', function (): void {
    $this->artisan('tenancy:deploy-schema', ['--tenant' => ['deploy-schema-maintenance']])
        ->expectsOutputToContain('MAINTENANCE REQUIRED')
        ->assertExitCode(Command::FAILURE);
});

test('operator command refreshes stale live schema evidence without changing provisioning history', function (): void {
    [$tenant] = provisionTestTenant(
        'deploy-schema-ready',
        'deploy-schema-ready.localhost',
    );
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $originalCompletedAt = $attempt->completed_at?->toISOString();
    $originalGeneration = (int) $attempt->run_generation;

    expect($tenant->fresh()->isReadyForActivation())->toBeTrue();

    DB::connection('central')
        ->table('tenant_schema_deployments')
        ->where('tenant_id', $tenant->getTenantKey())
        ->update(['migration_content_digest' => str_repeat('0', 64)]);

    expect($tenant->fresh()->isReadyForActivation())->toBeFalse();

    app(MaintenanceMode::class)->activate([]);

    $this->artisan('tenancy:deploy-schema', [
        '--tenant' => [(string) $tenant->getTenantKey()],
    ])
        ->expectsOutputToContain(
            "DEPLOYED: tenant [{$tenant->getTenantKey()}] schema verified and attested",
        )
        ->assertSuccessful();

    $deployment = TenantSchemaDeployment::query()
        ->findOrFail($tenant->getTenantKey());
    $expected = app(TenantMigrationRunner::class)->expectedEvidence();

    expect($tenant->fresh()->isReadyForActivation())->toBeTrue()
        ->and((string) $deployment->migration_content_digest)
        ->toBe((string) $expected['checksum'])
        ->and((string) $deployment->schema_fingerprint)
        ->toMatch('/\A[a-f0-9]{64}\z/D')
        ->and((string) $deployment->provisioning_attempt_id)
        ->toBe((string) $attempt->getKey())
        ->and((int) $deployment->run_generation)->toBe($originalGeneration)
        ->and($attempt->fresh()->completed_at?->toISOString())->toBe($originalCompletedAt)
        ->and((int) $attempt->fresh()->run_generation)->toBe($originalGeneration);
});

test('tenant migrator connection failure exposes only a safe error code', function (): void {
    [$tenant] = provisionTestTenant(
        'deploy-schema-safe',
        'deploy-schema-safe.localhost',
    );
    $original = config('database.connections.tenant_migration');
    $invalid = $original;
    $invalid['password'] = '';
    app(MaintenanceMode::class)->activate([]);

    try {
        DB::purge('tenant_migration');
        config()->set('database.connections.tenant_migration', $invalid);

        $this->artisan('tenancy:deploy-schema', [
            '--tenant' => [(string) $tenant->getTenantKey()],
        ])
            ->expectsOutputToContain('[migration_failed]')
            ->doesntExpectOutputToContain('SQLSTATE')
            ->assertExitCode(Command::FAILURE);
    } finally {
        DB::purge('tenant_migration');
        config()->set('database.connections.tenant_migration', $original);
    }
});

test('schema deployment contends on the same lifecycle lock as provisioning', function (): void {
    $username = 'tl_'.substr(hash('sha256', (string) microtime(true)), 0, 20);
    $password = 'lock-test-'.bin2hex(random_bytes(16));
    $admin = DB::connection('tenant_provisioner');
    $account = $admin->getPdo()->quote($username)
        .'@'.$admin->getPdo()->quote('%');
    $admin->unprepared(
        "CREATE USER {$account} IDENTIFIED BY "
        .$admin->getPdo()->quote($password),
    );
    $originalLock = config('database.connections.tenant_lifecycle_lock');
    $usageOnlyLock = $originalLock;
    $usageOnlyLock['database'] = null;
    $usageOnlyLock['username'] = $username;
    $usageOnlyLock['password'] = $password;
    config()->set('database.connections.tenant_lifecycle_lock', $usageOnlyLock);
    DB::purge('tenant_lifecycle_lock');

    $connectionName = 'tenant_lifecycle_lock_competitor';
    config()->set("database.connections.{$connectionName}", $usageOnlyLock);
    config()->set('tenancy.provisioning_lock_timeout', 0);
    DB::purge($connectionName);

    try {
        [$tenant] = provisionTestTenant(
            'deploy-schema-lock',
            'deploy-schema-lock.localhost',
        );
        $connection = DB::connection($connectionName);
        $lockName = 'tp:'.substr(
            hash('sha256', (string) $tenant->getTenantKey()),
            0,
            60,
        );
        expect((int) $connection->selectOne(
            'SELECT GET_LOCK(?, 0) AS acquired',
            [$lockName],
        )->acquired)->toBe(1);
        app(MaintenanceMode::class)->activate([]);

        $this->artisan('tenancy:deploy-schema', [
            '--tenant' => [(string) $tenant->getTenantKey()],
        ])
            ->expectsOutputToContain('[database_lock_timeout]')
            ->assertExitCode(Command::FAILURE);

        expect((int) $connection->selectOne(
            'SELECT RELEASE_LOCK(?) AS released',
            [$lockName],
        )->released)->toBe(1);
    } finally {
        DB::purge('tenant_lifecycle_lock');
        DB::purge($connectionName);
        config()->set('database.connections.tenant_lifecycle_lock', $originalLock);
        $admin->unprepared("DROP USER IF EXISTS {$account}");
    }
});

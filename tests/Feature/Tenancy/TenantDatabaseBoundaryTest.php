<?php

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningStage;
use App\Enums\TenantDatabaseOwnerKind;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Services\Tenancy\TenantSchemaDeploymentRecorder;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\MySqlRuntimeAccountManager;
use App\Tenancy\SafeMySqlDatabaseManager;
use App\Tenancy\TenantDatabaseOwnershipMarker;
use App\Tenancy\TenantMigrationRunner;
use App\Tenancy\TenantRuntimeCredentialIssuer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Stancl\Tenancy\DatabaseConfig;

test('tenant database and runtime user identifiers are bounded stable and internal', function (): void {
    $tenant = new Tenant(['id' => 'shop_a-0123456789ab']);

    expect(MySqlTenantIdentifier::databaseNameFor($tenant))
        ->toBe('testing_shop_a-0123456789ab')
        ->and(MySqlTenantIdentifier::runtimeUsernameFor($tenant))
        ->toMatch('/\Atr_[a-f0-9]{24}\z/')
        ->and(mb_strlen(MySqlTenantIdentifier::runtimeUsernameFor($tenant)))->toBeLessThanOrEqual(32)
        ->and(mb_strlen(MySqlTenantIdentifier::databaseNameFor($tenant)))->toBeLessThanOrEqual(64);
});

test('tenant database identifier rejects unsafe values', function (): void {
    expect(function (): void {
        MySqlTenantIdentifier::assertDatabaseName('testing_bad name');
    })
        ->toThrow(DomainException::class)
        ->and(function (): void {
            MySqlTenantIdentifier::assertDatabaseName('tenant_shop_a');
        })
        ->toThrow(DomainException::class)
        ->and(function (): void {
            MySqlTenantIdentifier::assertRuntimeUsername('tr_not-a-runtime-user');
        })
        ->toThrow(DomainException::class);
});

test('tenant database identifier rejects compatibility suffixes', function (): void {
    $originalSuffix = config('tenancy.database.suffix');
    config()->set('tenancy.database.suffix', '_legacy');

    try {
        expect(fn () => MySqlTenantIdentifier::databaseNameFor(new Tenant(['id' => 'shop_a'])))
            ->toThrow(DomainException::class, 'suffix must be empty');
    } finally {
        config()->set('tenancy.database.suffix', $originalSuffix);
    }
});

test('destructive test guard rejects a production tenant prefix before connecting', function (): void {
    $originalPrefix = config('tenancy.database.prefix');
    config()->set('tenancy.database.prefix', 'tenant_');

    try {
        expect(function (): void {
            assertDestructiveTestEnvironment();
        })->toThrow(LogicException::class, 'testing_ prefix');
    } finally {
        config()->set('tenancy.database.prefix', $originalPrefix);
    }
});

test('destructive test guard requires explicit environment opt in', function (): void {
    $originalOptIn = config('tenancy.destructive_tests_allowed');
    config()->set('tenancy.destructive_tests_allowed', false);

    try {
        expect(fn () => assertDestructiveTestEnvironment())
            ->toThrow(LogicException::class, 'explicit environment opt-in');
    } finally {
        config()->set('tenancy.destructive_tests_allowed', $originalOptIn);
    }
});

test('destructive test guard rejects a configured central URL before connecting', function (): void {
    $originalUrl = config('database.connections.central.url');
    config()->set('database.connections.central.url', 'mysql://not-a-test-target');

    try {
        expect(function (): void {
            assertDestructiveTestEnvironment();
        })->toThrow(LogicException::class, 'empty central database URL');
    } finally {
        config()->set('database.connections.central.url', $originalUrl);
    }
});

test('destructive test guard requires the isolated sail mysql host and port', function (): void {
    $originalHost = config('database.connections.central.host');
    $originalPort = config('database.connections.central.port');

    try {
        config()->set('database.connections.central.host', '127.0.0.1');
        expect(fn () => assertDestructiveTestEnvironment())
            ->toThrow(LogicException::class, 'isolated Sail MySQL service');

        config()->set('database.connections.central.host', 'mysql');
        config()->set('database.connections.central.port', 13306);
        expect(fn () => assertDestructiveTestEnvironment())
            ->toThrow(LogicException::class, 'isolated Sail MySQL service');
    } finally {
        config()->set('database.connections.central.host', $originalHost);
        config()->set('database.connections.central.port', $originalPort);
    }
});

test('maximum controller tenant identifier remains within the MySQL database limit', function (): void {
    $tenant = new Tenant(['id' => 'a'.str_repeat('b', 52)]);

    expect(mb_strlen(MySqlTenantIdentifier::databaseNameFor($tenant)))->toBe(61)
        ->and(MySqlTenantIdentifier::databaseNameFor($tenant))->toStartWith('testing_');
});

test('tenant connection ignores URLs and accepts only validated database names', function (): void {
    $manager = new SafeMySqlDatabaseManager;

    $connection = $manager->makeConnectionConfig([
        'url' => 'mysql://untrusted.example/central',
        'database' => 'central',
        'host' => 'mysql',
    ], 'testing_shop_a');

    expect($connection)
        ->not->toHaveKey('url')
        ->and($connection['database'])->toBe('testing_shop_a')
        ->and(config('database.connections.tenant_template'))->not->toHaveKey('url')
        ->and(function () use ($manager): void {
            $manager->makeConnectionConfig([], 'testing_bad name');
        })
        ->toThrow(DomainException::class);
});

test('tenant virtual database fields cannot override the canonical connection', function (): void {
    assertDestructiveTestEnvironment();

    $id = 'canonical-'.Str::lower(Str::random(10));
    $tenant = Tenant::query()->create([
        'id' => $id,
        'shop_name' => 'Canonical Connection',
        'owner_name' => 'Test Owner',
        'email' => $id.'@example.test',
        'status' => 'pending',
        'requested_status' => 'active',
    ]);
    $GLOBALS['provisioned_test_tenant_ids'][$id] = true;
    $GLOBALS['provisioned_test_tenant_databases'][$id] = true;

    $tenant->forceFill([
        'tenancy_db_connection' => 'central',
        'tenancy_db_name' => 'testing_hijacked',
        'tenancy_db_host' => 'attacker.invalid',
        'tenancy_db_port' => '4406',
        'tenancy_db_username' => 'attacker',
        'tenancy_db_password' => 'secret',
        'tenancy_db_socket' => '/tmp/attacker.sock',
        'tenancy_db_charset' => 'latin1',
        'tenancy_db_collation' => 'latin1_bin',
        'tenancy_db_url' => 'mysql://attacker.invalid/hijacked',
    ])->save();

    $tenant = $tenant->fresh();
    $template = config('database.connections.tenant_template');
    $attempt = TenantProvisioningAttempt::startForTenant($tenant, 1, 'active', Hash::make('password'));
    $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Migrated,
    ])->save();
    $credential = app(TenantRuntimeCredentialIssuer::class)->issueFor($tenant->fresh(), $attempt);
    $attempt->forceFill(['stage' => ProvisioningStage::RuntimeGranted])->save();
    $expectedDatabase = MySqlTenantIdentifier::databaseNameFor($tenant);
    $rawData = DB::connection('central')->table('tenants')->where('id', $id)->value('data');

    expect((array) json_decode((string) $rawData, true, 512, JSON_THROW_ON_ERROR))
        ->toHaveKey('tenancy_db_name', 'testing_hijacked')
        ->and($tenant->database()->getName())->toBe($expectedDatabase)
        ->and($tenant->database()->getTemplateConnectionName())->toBe('tenant_template')
        ->and($tenant->toArray())->not->toHaveKeys([
            'data',
            'tenancy_db_name',
            'tenancy_db_username',
            'tenancy_db_password',
        ]);

    $manager = app(SafeMySqlDatabaseManager::class);
    $manager->setConnection('tenant_provisioner');
    $manager->createDatabase($tenant);
    app(TenantDatabaseOwnershipMarker::class)->create(
        DB::connection('tenant_provisioner'),
        $tenant,
        TenantDatabaseOwnerKind::Provisioning,
        (string) $attempt->getKey(),
    );
    app(TenantMigrationRunner::class)->migrate($tenant);
    app(MySqlRuntimeAccountManager::class)->grant($tenant, $credential);
    $GLOBALS['provisioned_test_tenant_runtime_accounts'][$tenant->getTenantKey()] = true;
    $completedAt = now();
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Succeeded,
        'stage' => ProvisioningStage::Verified,
        'claimed_at' => $completedAt,
        'database_created_at' => $completedAt,
        'migrated_at' => $completedAt,
        'runtime_granted_at' => $completedAt,
        'admin_created_at' => $completedAt,
        'verified_at' => $completedAt,
        'completed_at' => $completedAt,
    ])->save();
    $tenant->domains()->create(['domain' => $id.'.example.test']);
    app(TenantSchemaDeploymentRecorder::class)->record($tenant, $attempt);
    $tenant->forceFill([
        'status' => 'active',
        'provisioned_at' => $completedAt,
    ])->save();

    $tenant = $tenant->fresh();
    $connection = $tenant->database()->connection();
    expect($connection)->not->toHaveKey('url')
        ->and($connection['database'])->toBe($expectedDatabase)
        ->and($connection['host'])->toBe($template['host'])
        ->and($connection['port'])->toBe($template['port'])
        ->and($connection['username'])->toBe($credential->runtime_username)
        ->and($connection['password'])->toBe($credential->runtime_password)
        ->and($connection['unix_socket'])->toBe($template['unix_socket'])
        ->and($connection['charset'])->toBe($template['charset'])
        ->and($connection['collation'])->toBe($template['collation']);

    tenancy()->initialize($tenant);

    try {
        expect(DB::connection('tenant')->getDatabaseName())->toBe($expectedDatabase);
    } finally {
        tenancy()->end();
    }
});

test('safe database manager rejects a noncanonical database from tenant context', function (): void {
    $manager = new SafeMySqlDatabaseManager;
    $tenant = Mockery::mock(Tenant::class);
    $database = Mockery::mock(DatabaseConfig::class);

    $tenant->shouldReceive('database')->once()->andReturn($database);
    $tenant->shouldReceive('getTenantKey')->once()->andReturn('shop_a');
    $database->shouldReceive('getName')->once()->andReturn('testing_other_shop');

    expect(fn () => $manager->createDatabase($tenant))
        ->toThrow(DomainException::class, 'not canonical');
});

test('safe database manager refuses automated deletion before connecting', function (): void {
    $manager = new SafeMySqlDatabaseManager;
    $tenant = Mockery::mock(Tenant::class);

    expect(function () use ($manager, $tenant): void {
        $manager->deleteDatabase($tenant);
    })
        ->toThrow(RuntimeException::class, 'Automated tenant database deletion is disabled.');
});

<?php

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Models\Tenant;
use App\Models\TenantCopyEvidence;
use App\Models\TenantDatabaseCredential;
use App\Models\TenantDataCopy;
use App\Models\TenantProvisioningAttempt;
use App\Services\Tenancy\CutoverEvidenceAuthenticator;
use App\Services\Tenancy\TenantCopyManifest;
use App\Services\Tenancy\TenantCopyPreflight;
use App\Services\Tenancy\TenantSchemaDeploymentRecorder;
use App\Support\Tenancy\MySqlConnectionTarget;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\LegacyCopySourceBarrier;
use App\Tenancy\MySqlRuntimeAccountManager;
use App\Tenancy\MySqlTenantProvisioningLock;
use App\Tenancy\SafeMySqlDatabaseManager;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Stancl\Tenancy\Contracts\TenantDatabaseManager;
use Stancl\Tenancy\Database\DatabaseManager;
use Stancl\Tenancy\DatabaseConfig;
use Stancl\Tenancy\Events\CreatingDatabase;

/**
 * These are deliberately real MySQL integration tests. The targeted test command
 * runs them against a disposable Compose project, never a developer/live database.
 */
beforeEach(function (): void {
    assertDestructiveTestEnvironment();
    copyTestEndTenancy();
    app(MaintenanceMode::class)->deactivate();
    copyTestDropDestinationDatabases();

    Artisan::call('migrate:fresh', [
        '--database' => 'central',
        '--force' => true,
    ]);

    copyTestCreateLegacyCentralSchema();
    copyTestSeedLegacyCentralData();
});

afterEach(function (): void {
    assertDestructiveTestEnvironment();
    copyTestEndTenancy();
    app(MaintenanceMode::class)->deactivate();
    copyTestDropDestinationDatabases();
    RefreshDatabaseState::$migrated = false;
});

test('the copy command requires exactly one tenant selection mode', function (): void {
    $this->artisan('tenancy:copy-central-data')
        ->expectsOutputToContain('Choose exactly one selection mode')
        ->assertExitCode(Command::INVALID);

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha'], '--all' => true])
        ->expectsOutputToContain('Choose exactly one selection mode')
        ->assertExitCode(Command::INVALID);
});

test('resume and force cannot be combined', function (): void {
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--resume' => true,
        '--force' => true,
    ])
        ->expectsOutputToContain('--resume and --force are mutually exclusive')
        ->assertExitCode(Command::INVALID);
});

test('chunk size is bounded', function (int $chunk): void {
    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha'], '--chunk' => $chunk])
        ->expectsOutputToContain('--chunk must be an integer from 1 through 5000')
        ->assertExitCode(Command::INVALID);
})->with([0, 5001]);

test('a real copy is refused unless the application is in maintenance mode', function (): void {
    expect(app()->isDownForMaintenance())->toBeFalse();

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->expectsOutputToContain('SOURCE FREEZE REQUIRED')
        ->expectsOutputToContain('stop old web writers, every queue worker')
        ->assertExitCode(Command::FAILURE);
});

test('an absent dry-run destination is explicitly unverified', function (): void {
    $manager = Mockery::mock(TenantDatabaseManager::class);
    $manager->shouldReceive('databaseExists')->once()->with('tenant_missing')->andReturnFalse();

    $database = Mockery::mock(DatabaseConfig::class);
    $database->shouldReceive('manager')->once()->andReturn($manager);
    $database->shouldReceive('getName')->once()->andReturn('tenant_missing');

    $tenant = Mockery::mock(Tenant::class);
    $tenant->shouldReceive('database')->once()->andReturn($database);

    expect(fn () => app(TenantCopyPreflight::class)->assertDestinationDatabaseExistsForDryRun($tenant))
        ->toThrow(RuntimeException::class, 'UNVERIFIED');
});

test('copy destination target identity rejects live session database drift', function (): void {
    copyTestProvisionDestination('copy-alpha');
    copyTestProvisionDestination('copy-beta');
    $previousTenantConfig = config('database.connections.tenant');
    $tenantConfig = config('database.connections.tenant_migration');
    $tenantConfig['database'] = copyTestDatabaseName('copy-alpha');
    config()->set('database.connections.tenant', $tenantConfig);
    DB::purge('tenant');
    $connection = DB::connection('tenant');
    $alphaDatabase = quoteTestTenantDatabase(copyTestDatabaseName('copy-alpha'));
    $betaDatabase = quoteTestTenantDatabase(copyTestDatabaseName('copy-beta'));
    $connection->statement("USE {$betaDatabase}");

    try {
        expect(MySqlConnectionTarget::matches(
            $connection,
            'tenant',
            copyTestDatabaseName('copy-alpha'),
        ))->toBeFalse();
    } finally {
        $connection->statement("USE {$alphaDatabase}");
        DB::purge('tenant');
        config()->set('database.connections.tenant', $previousTenantConfig);
    }
});

test('the manifest has a stable dependency order and strips tenant ownership metadata', function (): void {
    $manifest = app(TenantCopyManifest::class);

    expect($manifest->tables())->toBe([
        'users',
        'categories',
        'customers',
        'products',
        'quotations',
        'quotation_items',
        'sales',
        'sale_items',
        'repair_jobs',
        'repair_items',
        'stock_logs',
        'packages',
        'package_items',
    ])->and($manifest->targetRow([
        'id' => 10,
        'tenant_id' => 'copy-alpha',
        'name' => 'Cable',
    ]))->toBe([
        'id' => 10,
        'name' => 'Cable',
    ])->and(TenantCopyManifest::QUOTATION_CONVERSION_PHASE)
        ->toBe('quotations.converted_sale_id')
        ->and($manifest->classifications()['users'])->toBe(TenantCopyManifest::CLASS_TENANT_ROOT)
        ->and($manifest->classifications()['quotation_items'])->toBe(TenantCopyManifest::CLASS_INHERITED_CHILD)
        ->and($manifest->classifications()['tenants'])->toBe(TenantCopyManifest::CLASS_CENTRAL_ONLY)
        ->and($manifest->classifications()['backup_runs'])->toBe(TenantCopyManifest::CLASS_CENTRAL_ONLY)
        ->and($manifest->classifications()['backup_artifacts'])->toBe(TenantCopyManifest::CLASS_CENTRAL_ONLY)
        ->and($manifest->classifications()['restore_drills'])->toBe(TenantCopyManifest::CLASS_CENTRAL_ONLY)
        ->and($manifest->classifications()['sessions'])->toBe(TenantCopyManifest::CLASS_EPHEMERAL);
});

test('dry run verifies an existing destination and performs zero writes', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
    ])->assertSuccessful();

    copyTestInTenant('copy-alpha', function (): void {
        DB::connection('tenant')->table('sessions')->insert([
            'id' => 'dry-run-sentinel',
            'user_id' => null,
            'ip_address' => null,
            'user_agent' => null,
            'payload' => 'unchanged',
            'last_activity' => 1,
        ]);
    });

    $sourceBefore = copyTestLegacySourceDigest();
    $targetBefore = copyTestTargetDigest('copy-alpha');
    $autoIncrementBefore = copyTestAutoIncrementMap('copy-alpha');
    $copyBefore = TenantDataCopy::query()
        ->where('tenant_id', 'copy-alpha')
        ->firstOrFail()
        ->getRawOriginal();

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--dry-run' => true,
    ])
        ->expectsOutputToContain('VERIFIED')
        ->assertSuccessful();

    expect(copyTestLegacySourceDigest())->toBe($sourceBefore)
        ->and(copyTestTargetDigest('copy-alpha'))->toBe($targetBefore)
        ->and(copyTestAutoIncrementMap('copy-alpha'))->toBe($autoIncrementBefore)
        ->and(TenantDataCopy::query()->where('tenant_id', 'copy-alpha')->firstOrFail()->getRawOriginal())
        ->toBe($copyBefore)
        ->and(copyTestDatabaseExists('copy-beta'))->toBeFalse();
});

test('read only migration verification keeps one mysql session and denies writes', function (): void {
    copyTestProvisionDestination('copy-alpha');
    $tenant = Tenant::query()->findOrFail('copy-alpha');
    $observed = [];

    app(TenantMigrationRunner::class)->inspectReadOnly(
        $tenant,
        function (string $connectionName) use (&$observed): void {
            $connection = DB::connection($connectionName);
            $observed['before'] = (int) $connection->scalar('SELECT CONNECTION_ID()');
            $observed['migrations'] = app(TenantMigrationRunner::class)
                ->verifyConnection($connectionName);
            $observed['after'] = (int) $connection->scalar('SELECT CONNECTION_ID()');

            try {
                $connection->statement('UPDATE migrations SET batch = batch WHERE 1 = 0');
                throw new RuntimeException('Read-only transaction unexpectedly accepted a write.');
            } catch (QueryException $exception) {
                $observed['write_error'] = (int) ($exception->errorInfo[1] ?? 0);
            }
        },
    );

    expect($observed['before'])->toBe($observed['after'])
        ->and($observed['write_error'])->toBe(1792)
        ->and($observed['migrations']['checksum'])->toBe(
            app(TenantMigrationRunner::class)->expectedEvidence()['checksum'],
        );
});

test('dry run rejects live decimal drift with unchanged row counts', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->assertSuccessful();

    copyTestInTenant('copy-alpha', function (): void {
        DB::connection('tenant')->table('products')->where('id', 1301)->update([
            'price' => '1234.51',
        ]);
    });

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--dry-run' => true,
    ])
        ->expectsOutputToContain(ProvisioningErrorCode::VerificationFailed->safeMessage())
        ->assertFailed();
});

test('copy preflight rejects a missing offline operation unique index', function (): void {
    copyTestProvisionDestination('copy-alpha');
    copyTestTenantStatement(
        'copy-alpha',
        'ALTER TABLE `sales` DROP INDEX `sales_client_operation_id_unique`',
    );

    expect(fn () => copyTestInTenant(
        'copy-alpha',
        fn () => app(TenantCopyPreflight::class)->inspectTarget(),
    ))->toThrow(RuntimeException::class, 'destination metadata');
});

test('copy preflight rejects a prefix-only offline operation unique index', function (): void {
    copyTestProvisionDestination('copy-alpha');
    copyTestTenantStatement('copy-alpha', [
        'ALTER TABLE `sales` DROP INDEX `sales_client_operation_id_unique`',
        'ALTER TABLE `sales` ADD UNIQUE INDEX `sales_client_operation_id_unique` (`client_operation_id`(8))',
    ]);

    expect(fn () => copyTestInTenant(
        'copy-alpha',
        fn () => app(TenantCopyPreflight::class)->inspectTarget(),
    ))->toThrow(RuntimeException::class, 'destination metadata');
});

test('copy preflight rejects an offline payload hash default', function (): void {
    copyTestProvisionDestination('copy-alpha');
    copyTestTenantStatement(
        'copy-alpha',
        "ALTER TABLE `sales` MODIFY `client_payload_hash` CHAR(64) NULL DEFAULT 'unsafe'",
    );

    expect(fn () => copyTestInTenant(
        'copy-alpha',
        fn () => app(TenantCopyPreflight::class)->inspectTarget(),
    ))->toThrow(RuntimeException::class, 'destination metadata');
});

test('copy preflight rejects an unapproved future destination column', function (): void {
    copyTestProvisionDestination('copy-alpha');
    copyTestTenantStatement(
        'copy-alpha',
        'ALTER TABLE `sales` ADD `unapproved_future_metadata` VARCHAR(255) NULL',
    );

    expect(fn () => copyTestInTenant(
        'copy-alpha',
        fn () => app(TenantCopyPreflight::class)->inspectTarget(),
    ))->toThrow(RuntimeException::class, 'schemas differ');
});

test('cross tenant references abort before checkpoint or destination provisioning', function (): void {
    DB::connection('central')->table('products')->where('id', 1301)->update(['category_id' => 2101]);
    $sourceBefore = copyTestLegacySourceDigest();
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-beta']])
        ->expectsOutputToContain(ProvisioningErrorCode::CopyPreflightFailed->safeMessage())
        ->assertFailed();

    expect(copyTestDatabaseExists('copy-alpha'))->toBeFalse()
        ->and(TenantDataCopy::query()->count())->toBe(0)
        ->and(copyTestLegacySourceDigest())->toBe($sourceBefore);
});

test('global ownership gate rejects null tenant roots before any destination create call', function (): void {
    DB::connection('central')->statement(
        'ALTER TABLE customers MODIFY tenant_id VARCHAR(255) NULL'
    );
    DB::connection('central')->table('customers')->where('id', 1201)->update(['tenant_id' => null]);
    $databaseManager = Mockery::mock(DatabaseManager::class);
    $databaseManager->shouldNotReceive('ensureTenantCanBeCreated');
    app()->instance(DatabaseManager::class, $databaseManager);
    Event::fake([CreatingDatabase::class]);
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-beta']])
        ->expectsOutputToContain(ProvisioningErrorCode::CopyPreflightFailed->safeMessage())
        ->assertFailed();

    Event::assertNotDispatched(CreatingDatabase::class);
    expect(copyTestDatabaseExists('copy-alpha'))->toBeFalse()
        ->and(copyTestDatabaseExists('copy-beta'))->toBeFalse()
        ->and(TenantDataCopy::query()->count())->toBe(0);
});

test('global ownership gate rejects unknown tenant roots omitted by selection', function (): void {
    DB::connection('central')->table('customers')->where('id', 1201)->update([
        'tenant_id' => 'unknown-tenant',
    ]);
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-beta']])
        ->expectsOutputToContain(ProvisioningErrorCode::CopyPreflightFailed->safeMessage())
        ->assertFailed();

    expect(copyTestDatabaseExists('copy-beta'))->toBeFalse()
        ->and(TenantDataCopy::query()->count())->toBe(0);
});

test('global ownership gate rejects tenant-bound super administrators', function (): void {
    DB::connection('central')->table('users')->where('id', 101)->update([
        'role' => 'super_admin',
    ]);
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->expectsOutputToContain(ProvisioningErrorCode::CopyPreflightFailed->safeMessage())
        ->assertFailed();

    expect(copyTestDatabaseExists('copy-alpha'))->toBeFalse();
});

test('global ownership gate rejects unowned and unknown tenant users', function (mixed $tenantId): void {
    DB::connection('central')->table('users')->where('id', 101)->update([
        'tenant_id' => $tenantId,
    ]);
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->expectsOutputToContain(ProvisioningErrorCode::CopyPreflightFailed->safeMessage())
        ->assertFailed();

    expect(copyTestDatabaseExists('copy-alpha'))->toBeFalse();
})->with([
    'null owner' => [null],
    'unknown owner' => ['unknown-tenant'],
]);

test('global ownership gate rejects children inherited from an unknown parent owner', function (): void {
    DB::connection('central')->table('quotations')->where('id', 1401)->update([
        'tenant_id' => 'unknown-tenant',
    ]);
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-beta']])
        ->expectsOutputToContain(ProvisioningErrorCode::CopyPreflightFailed->safeMessage())
        ->assertFailed();

    expect(copyTestDatabaseExists('copy-beta'))->toBeFalse()
        ->and(TenantDataCopy::query()->count())->toBe(0);
});

test('all selection cannot omit invalid ownership rows', function (): void {
    DB::connection('central')->table('packages')->where('id', 4101)->update([
        'tenant_id' => 'unknown-tenant',
    ]);
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--all' => true])
        ->expectsOutputToContain(ProvisioningErrorCode::CopyPreflightFailed->safeMessage())
        ->assertFailed();

    expect(copyTestDatabaseExists('copy-alpha'))->toBeFalse()
        ->and(copyTestDatabaseExists('copy-beta'))->toBeFalse()
        ->and(TenantDataCopy::query()->count())->toBe(0);
});

test('empty all selection cannot bypass global classification or ownership', function (): void {
    DB::connection('central')->table('tenants')->delete();
    Schema::connection('central')->create('stranded_business_rows', function ($table): void {
        $table->id();
        $table->string('tenant_id');
    });
    copyTestEnterMaintenanceMode();

    try {
        $this->artisan('tenancy:copy-central-data', ['--all' => true])
            ->expectsOutputToContain(ProvisioningErrorCode::CopyPreflightFailed->safeMessage())
            ->assertFailed();

        expect(copyTestDatabaseExists('copy-alpha'))->toBeFalse()
            ->and(copyTestDatabaseExists('copy-beta'))->toBeFalse()
            ->and(TenantDataCopy::query()->count())->toBe(0);
    } finally {
        Schema::connection('central')->dropIfExists('stranded_business_rows');
    }
});

test('unclassified central business tables fail closed before destination creation', function (): void {
    Schema::connection('central')->create('promotions', function ($table): void {
        $table->id();
        $table->string('tenant_id');
        $table->string('name');
    });
    Event::fake([CreatingDatabase::class]);
    copyTestEnterMaintenanceMode();

    try {
        $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
            ->expectsOutputToContain(ProvisioningErrorCode::CopyPreflightFailed->safeMessage())
            ->assertFailed();

        Event::assertNotDispatched(CreatingDatabase::class);
        expect(copyTestDatabaseExists('copy-alpha'))->toBeFalse()
            ->and(TenantDataCopy::query()->count())->toBe(0);
    } finally {
        Schema::connection('central')->dropIfExists('promotions');
    }
});

test('orphan children abort before checkpoint or destination provisioning', function (): void {
    DB::connection('central')->statement('SET FOREIGN_KEY_CHECKS=0');
    DB::connection('central')->table('quotation_items')->insert([
        'id' => 9991,
        'quotation_id' => 999999,
        'product_id' => null,
        'name' => 'Unassignable',
        'uom' => null,
        'unit_price' => '1.00',
        'quantity' => 1,
        'line_total' => '1.00',
        'created_at' => '2026-07-01 01:02:03',
        'updated_at' => '2026-07-01 01:02:03',
    ]);
    DB::connection('central')->statement('SET FOREIGN_KEY_CHECKS=1');
    $sourceBefore = copyTestLegacySourceDigest();
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->expectsOutputToContain(ProvisioningErrorCode::CopyPreflightFailed->safeMessage())
        ->assertFailed();

    expect(copyTestDatabaseExists('copy-alpha'))->toBeFalse()
        ->and(TenantDataCopy::query()->count())->toBe(0)
        ->and(copyTestLegacySourceDigest())->toBe($sourceBefore);
});

test('source barrier blocks business writes while central lifecycle writes continue', function (): void {
    $writer = copyTestIndependentPdo();
    $writer->exec('SET SESSION lock_wait_timeout = 1');
    $tenant = Tenant::query()->findOrFail('copy-alpha');

    app(LegacyCopySourceBarrier::class)->run(function () use ($writer, $tenant): void {
        try {
            $writer->exec("UPDATE categories SET name = 'barrier-bypass' WHERE id = 1101");
            $this->fail('Expected the legacy business write to time out behind the read barrier.');
        } catch (PDOException $exception) {
            expect((int) ($exception->errorInfo[1] ?? 0))->toBe(1205);
        }

        $attempt = TenantProvisioningAttempt::startForTenant(
            $tenant,
            1,
            'active',
            '$2y$04$Q4aodMxXQ3Bo1cfxryuAiOr7qkWwa1e.6PuazQmdgnMtFWSZKq8Ka',
        );

        expect($attempt->exists)->toBeTrue()
            ->and((string) $attempt->tenant_id)->toBe('copy-alpha');
    });

    expect(DB::connection('central')->table('categories')->where('id', 1101)->value('name'))
        ->toBe('Alpha Electrical');
});

test('source barrier fails closed when its mysql session is lost', function (): void {
    $barrier = app(LegacyCopySourceBarrier::class);

    expect(fn () => $barrier->run(function () use ($barrier): void {
        DB::disconnect('legacy_copy_barrier');
        $barrier->assertHeld();
    }))->toThrow(RuntimeException::class, 'ownership was lost');
});

test('copies exact values into isolated databases and never mutates legacy source rows', function (): void {
    $sourceBefore = copyTestLegacySourceDigest();
    copyTestEnterMaintenanceMode();

    $exitCode = Artisan::call('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha', 'copy-beta'],
        '--chunk' => 1,
    ]);
    $this->assertSame(Command::SUCCESS, $exitCode, Artisan::output());

    expect(copyTestLegacySourceDigest())->toBe($sourceBefore)
        ->and(TenantDataCopy::query()->where('status', 'completed')->count())->toBe(2)
        ->and(TenantCopyEvidence::query()->count())->toBe(2);

    $alphaCopy = TenantDataCopy::query()->where('tenant_id', 'copy-alpha')->firstOrFail();
    $alphaEvidence = $alphaCopy->cutoverEvidence()->firstOrFail()->evidence;
    expect($alphaEvidence['data']['source_decimal_aggregates'])
        ->toBe($alphaEvidence['data']['target_decimal_aggregates'])
        ->and($alphaEvidence['data']['source_password_evidence'])
        ->toBe($alphaEvidence['data']['target_password_evidence'])
        ->and($alphaEvidence['data']['target_foreign_keys'])
        ->toHaveKey('quotations.converted_sale_id')
        ->and($alphaEvidence['data']['auto_increment']['probes']['categories']['pre_probe_next_id'])
        ->toBe($alphaEvidence['data']['auto_increment']['probes']['categories']['restored_next_id'])
        ->and($alphaEvidence['runtime'])->not->toHaveKey('runtime_username')
        ->and($alphaEvidence['runtime'])->toHaveKey('account_key_checksum');

    copyTestInTenant('copy-alpha', function (): void {
        $product = (array) DB::connection('tenant')->table('products')->find(1301);
        $user = (array) DB::connection('tenant')->table('users')->find(101);
        $quotation = (array) DB::connection('tenant')->table('quotations')->find(1401);

        expect(DB::connection('tenant')->table('products')->orderBy('id')->pluck('id')->all())->toBe([1301, 1302])
            ->and($product['price'])->toBe('1234.50')
            ->and($product['alt_price'])->toBeNull()
            ->and($product['created_at'])->toBe('2026-07-01 01:02:03')
            ->and($user['password'])->toBe('$2y$04$Q4aodMxXQ3Bo1cfxryuAiOr7qkWwa1e.6PuazQmdgnMtFWSZKq8Ka')
            ->and($user['remember_token'])->toBeNull()
            ->and($quotation['converted_sale_id'])->toBe(1601);

        DB::connection('tenant')->table('categories')->insert([
            'id' => 9900,
            'name' => 'Alpha-local same ID',
            'created_at' => null,
            'updated_at' => null,
        ]);
    });

    copyTestInTenant('copy-beta', function (): void {
        expect(DB::connection('tenant')->table('products')->orderBy('id')->pluck('id')->all())->toBe([2301])
            ->and(DB::connection('tenant')->table('products')->whereIn('id', [1301, 1302])->exists())->toBeFalse();

        DB::connection('tenant')->table('categories')->insert([
            'id' => 9900,
            'name' => 'Beta-local same ID',
            'created_at' => null,
            'updated_at' => null,
        ]);
    });

    expect(copyTestTenantValue('copy-alpha', 'categories', 9900, 'name'))->toBe('Alpha-local same ID')
        ->and(copyTestTenantValue('copy-beta', 'categories', 9900, 'name'))->toBe('Beta-local same ID');
});

test('completed legacy runtime account lock kills writers and final unlock restores access', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
    ])->assertSuccessful();

    $tenant = Tenant::query()->findOrFail('copy-alpha');
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $writer = copyTestRuntimePdo($tenant, $credential);
    expect((int) $writer->query('SELECT 1')->fetchColumn())->toBe(1);

    app(MySqlTenantProvisioningLock::class)->run(
        $tenant,
        fn () => app(MySqlRuntimeAccountManager::class)->lockCompletedLegacyCopy(
            $tenant,
            $attempt,
            $credential,
        ),
    );

    expect(fn () => $writer->exec(
        "INSERT INTO categories (id, name, created_at, updated_at) VALUES (9996, 'blocked', NULL, NULL)",
    ))->toThrow(PDOException::class)
        ->and(fn () => copyTestRuntimePdo($tenant, $credential))
        ->toThrow(PDOException::class);

    app(MySqlTenantProvisioningLock::class)->run(
        $tenant,
        fn () => app(MySqlRuntimeAccountManager::class)->unlockAfterLegacyCopy(
            $tenant,
            $attempt,
            $credential,
        ),
    );

    expect((int) copyTestRuntimePdo($tenant, $credential)->query('SELECT 1')->fetchColumn())
        ->toBe(1);
});

test('completed availability retry re-locks runtime account when privilege verification fails', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
    ])->assertSuccessful();

    $tenant = Tenant::query()->findOrFail('copy-alpha');
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $tenant->forceFill(['status' => 'inactive'])->save();
    $provisioner = DB::connection('tenant_provisioner');
    $account = $provisioner->getPdo()->quote((string) $credential->runtime_username)
        .'@'.$provisioner->getPdo()->quote((string) $credential->runtime_account_host);
    $database = MySqlTenantIdentifier::quoteDatabaseGrantIdentifier(
        MySqlTenantIdentifier::databaseNameFor($tenant),
    );
    $provisioner->unprepared("GRANT CREATE ON {$database}.* TO {$account}");

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
    ])
        ->expectsOutputToContain(ProvisioningErrorCode::VerificationFailed->safeMessage())
        ->assertFailed();

    expect($tenant->fresh()->status)->toBe('inactive')
        ->and($tenant->fresh()->provisioning_error)
        ->toBe(ProvisioningErrorCode::VerificationFailed->safeMessage())
        ->and(fn () => copyTestRuntimePdo($tenant, $credential))
        ->toThrow(PDOException::class);
});

test('completed availability retry refuses live target drift and keeps runtime locked', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
    ])->assertSuccessful();

    $tenant = Tenant::query()->findOrFail('copy-alpha');
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    copyTestInTenant('copy-alpha', function (): void {
        DB::connection('tenant')->table('products')->where('id', 1301)->update([
            'name' => 'Target drift before availability retry',
        ]);
    });

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
    ])
        ->expectsOutputToContain(ProvisioningErrorCode::VerificationFailed->safeMessage())
        ->assertFailed();

    expect($tenant->fresh()->status)->toBe('inactive')
        ->and(fn () => copyTestRuntimePdo($tenant, $credential))
        ->toThrow(PDOException::class);
});

test('completed availability retry refuses source drift and keeps runtime locked', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
    ])->assertSuccessful();

    $tenant = Tenant::query()->findOrFail('copy-alpha');
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    DB::connection('central')->table('products')->where('id', 1301)->update([
        'name' => 'Source drift before availability retry',
    ]);

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
    ])
        ->expectsOutputToContain(ProvisioningErrorCode::SourceDrift->safeMessage())
        ->assertFailed();

    expect($tenant->fresh()->status)->toBe('inactive')
        ->and(fn () => copyTestRuntimePdo($tenant, $credential))
        ->toThrow(PDOException::class);
});

test('a failed table chunk resumes from its verified checkpoint', function (): void {
    copyTestEnterMaintenanceMode();
    copyTestCreateFailedMigratedLifecycle('copy-alpha');
    copyTestTenantStatement('copy-alpha', <<<'SQL'
        CREATE TRIGGER copy_fail_product BEFORE INSERT ON products
        FOR EACH ROW
        BEGIN
            IF NEW.id = 1302 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected product chunk failure';
            END IF;
        END
        SQL);
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--chunk' => 1,
        '--resume' => true,
    ])->assertFailed();

    $copy = TenantDataCopy::query()->where('tenant_id', 'copy-alpha')->firstOrFail();
    expect($copy->status)->toBe('failed')
        ->and($copy->current_table)->toBe('products')
        ->and($copy->last_source_id)->toBe(1301)
        ->and($copy->progress['customers']['completed'])->toBeTrue()
        ->and(copyTestTenantIds('copy-alpha', 'products'))->toBe([1301]);

    copyTestTenantStatement('copy-alpha', 'DROP TRIGGER copy_fail_product');

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--chunk' => 1,
        '--resume' => true,
    ])->assertSuccessful();

    $copy->refresh();
    expect($copy->status)->toBe('completed')
        ->and($copy->attempt)->toBe(3)
        ->and(copyTestTenantIds('copy-alpha', 'products'))->toBe([1301, 1302]);
});

test('the deferred converted sale phase has its own resumable checkpoint', function (): void {
    copyTestEnterMaintenanceMode();
    copyTestCreateFailedMigratedLifecycle('copy-alpha');
    copyTestTenantStatement('copy-alpha', <<<'SQL'
        CREATE TRIGGER copy_fail_conversion BEFORE UPDATE ON quotations
        FOR EACH ROW
        BEGIN
            IF NEW.id = 1402 AND NEW.converted_sale_id IS NOT NULL THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected conversion chunk failure';
            END IF;
        END
        SQL);
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--chunk' => 1,
        '--resume' => true,
    ])->assertFailed();

    $copy = TenantDataCopy::query()->where('tenant_id', 'copy-alpha')->firstOrFail();
    expect($copy->status)->toBe('failed')
        ->and($copy->current_table)->toBe(TenantCopyManifest::QUOTATION_CONVERSION_PHASE)
        ->and($copy->last_source_id)->toBe(1401)
        ->and($copy->progress['package_items']['completed'])->toBeTrue()
        ->and($copy->progress)->not->toHaveKey(TenantCopyManifest::QUOTATION_CONVERSION_PHASE)
        ->and(copyTestTenantValue('copy-alpha', 'quotations', 1401, 'converted_sale_id'))->toBe(1601)
        ->and(copyTestTenantValue('copy-alpha', 'quotations', 1402, 'converted_sale_id'))->toBeNull();

    copyTestTenantStatement('copy-alpha', 'DROP TRIGGER copy_fail_conversion');

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--chunk' => 1,
        '--resume' => true,
    ])->assertSuccessful();

    $copy->refresh();
    expect($copy->status)->toBe('completed')
        ->and($copy->progress[TenantCopyManifest::QUOTATION_CONVERSION_PHASE]['completed'])->toBeTrue()
        ->and(copyTestTenantValue('copy-alpha', 'quotations', 1402, 'converted_sale_id'))->toBe(1602);
});

test('force clears a failed marked destination without reopening a completed tenant', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-beta'],
    ])->assertSuccessful();
    copyTestCreateFailedMigratedLifecycle('copy-alpha');

    $betaBefore = copyTestTargetDigest('copy-beta');
    copyTestInTenant('copy-alpha', function (): void {
        DB::connection('tenant')->table('sessions')->insert([
            'id' => 'stale-session',
            'user_id' => 101,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'fixture',
            'payload' => 'stale',
            'last_activity' => 1,
        ]);
        DB::connection('tenant')->table('password_reset_tokens')->insert([
            'email' => 'alpha-admin@example.test',
            'token' => 'stale-token',
            'created_at' => '2026-07-01 01:02:03',
        ]);
        DB::connection('tenant')->table('categories')->insert([
            'id' => 9998,
            'name' => 'target only',
            'created_at' => null,
            'updated_at' => null,
        ]);
    });
    $sourceBeforeForce = copyTestLegacySourceDigest();

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--force' => true,
    ])->assertSuccessful();

    copyTestInTenant('copy-alpha', function (): void {
        expect(DB::connection('tenant')->table('sessions')->count())->toBe(0)
            ->and(DB::connection('tenant')->table('password_reset_tokens')->count())->toBe(0)
            ->and(DB::connection('tenant')->table('categories')->where('id', 9998)->exists())->toBeFalse()
            ->and(DB::connection('tenant')->table('categories')->where('id', 1101)->value('name'))->toBe('Alpha Electrical');
    });

    expect(copyTestTargetDigest('copy-beta'))->toBe($betaBefore)
        ->and(copyTestLegacySourceDigest())->toBe($sourceBeforeForce);

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--force' => true,
    ])
        ->expectsOutputToContain(ProvisioningErrorCode::AttemptConflict->safeMessage())
        ->assertFailed();
});

test('an independent mysql advisory lock prevents a concurrent copy', function (): void {
    $tenantId = 'copy-alpha';
    $lockName = 'tp:'.substr(hash('sha256', $tenantId), 0, 60);
    $pdo = copyTestIndependentPdo();
    $statement = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $statement->execute([$lockName]);
    expect((int) $statement->fetchColumn())->toBe(1);
    copyTestEnterMaintenanceMode();

    try {
        $this->artisan('tenancy:copy-central-data', ['--tenant' => [$tenantId]])
            ->expectsOutputToContain(ProvisioningErrorCode::DatabaseLockTimeout->safeMessage())
            ->assertFailed();
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }

    expect(copyTestDatabaseExists($tenantId))->toBeFalse()
        ->and(TenantDataCopy::query()->count())->toBe(0);
});

test('a row count mismatch can never be marked completed', function (): void {
    copyTestEnterMaintenanceMode();
    copyTestCreateFailedMigratedLifecycle('copy-alpha');
    copyTestTenantStatement('copy-alpha', <<<'SQL'
        CREATE TRIGGER copy_add_extra_category AFTER INSERT ON users
        FOR EACH ROW
        BEGIN
            IF NEW.id = 101 THEN
                INSERT INTO categories (id, name, created_at, updated_at)
                VALUES (9997, 'injected extra row', NULL, NULL);
            END IF;
        END
        SQL);
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--resume' => true,
    ])
        ->expectsOutputToContain(ProvisioningErrorCode::CopyFailed->safeMessage())
        ->assertFailed();

    $copy = TenantDataCopy::query()->where('tenant_id', 'copy-alpha')->firstOrFail();
    expect($copy->status)->toBe('failed')
        ->and($copy->verified_at)->toBeNull()
        ->and($copy->completed_at)->toBeNull();
});

test('a checksum mismatch can never be marked completed', function (): void {
    copyTestEnterMaintenanceMode();
    copyTestCreateFailedMigratedLifecycle('copy-alpha');
    copyTestTenantStatement('copy-alpha', <<<'SQL'
        CREATE TRIGGER copy_corrupt_product BEFORE INSERT ON products
        FOR EACH ROW
        BEGIN
            IF NEW.id = 1301 THEN
                SET NEW.name = CONCAT(NEW.name, '-corrupt');
            END IF;
        END
        SQL);
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--resume' => true,
    ])
        ->expectsOutputToContain(ProvisioningErrorCode::CopyFailed->safeMessage())
        ->assertFailed();

    $copy = TenantDataCopy::query()->where('tenant_id', 'copy-alpha')->firstOrFail();
    expect($copy->status)->toBe('failed')
        ->and($copy->verified_at)->toBeNull()
        ->and($copy->completed_at)->toBeNull()
        ->and(copyTestTenantValue('copy-alpha', 'products', 1301, 'name'))->toBe('Alpha Cable-corrupt');
});

test('cutover guard live verifies every tenant and rejects post verification drift', function (): void {
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--all' => true])
        ->assertSuccessful();

    $this->artisan('tenancy:assert-copy-complete')
        ->expectsOutputToContain('Every central tenant has a linked, live-verified legacy copy')
        ->assertSuccessful();

    copyTestInTenant('copy-alpha', function (): void {
        DB::connection('tenant')->table('products')->where('id', 1301)->update([
            'name' => 'Post-verification drift',
        ]);
    });

    $this->artisan('tenancy:assert-copy-complete')
        ->expectsOutputToContain('CUTOVER ABORTED')
        ->assertFailed();
});

test('cutover guard rejects a physical foreign key action mismatch', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--all' => true])->assertSuccessful();

    copyTestTenantStatement(
        'copy-alpha',
        'ALTER TABLE `products` DROP FOREIGN KEY `products_category_id_foreign`',
    );
    copyTestTenantStatement('copy-alpha', <<<'SQL'
        ALTER TABLE `products`
        ADD CONSTRAINT `products_category_id_foreign`
            FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
            ON DELETE CASCADE
        SQL);

    $this->artisan('tenancy:assert-copy-complete')
        ->expectsOutputToContain('CUTOVER ABORTED')
        ->assertFailed();
});

test('cutover guard rejects a target orphan even when foreign key checks were bypassed', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--all' => true])->assertSuccessful();

    copyTestTenantStatement('copy-alpha', [
        'SET FOREIGN_KEY_CHECKS = 0',
        'UPDATE `products` SET `category_id` = 999999 WHERE `id` = 1301',
        'SET FOREIGN_KEY_CHECKS = 1',
    ]);

    $this->artisan('tenancy:assert-copy-complete')
        ->expectsOutputToContain('CUTOVER ABORTED')
        ->assertFailed();
});

test('cutover guard rejects an invalid copied non-admin password hash', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--all' => true])->assertSuccessful();

    copyTestInTenant('copy-alpha', function (): void {
        DB::connection('tenant')->table('users')->where('id', 102)->update([
            'password' => 'not-a-password-hash',
        ]);
    });

    $this->artisan('tenancy:assert-copy-complete')
        ->expectsOutputToContain('CUTOVER ABORTED')
        ->assertFailed();
});

test('cutover guard rejects destination-only metadata on a copied legacy sale', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--all' => true])->assertSuccessful();

    copyTestInTenant('copy-alpha', function (): void {
        DB::connection('tenant')->table('sales')->where('id', 1601)->update([
            'client_operation_id' => '019ff7b4-e8b0-7dca-9fd6-bf72c40c543a',
            'client_payload_hash' => str_repeat('a', 64),
        ]);
    });

    $this->artisan('tenancy:assert-copy-complete')
        ->expectsOutputToContain('CUTOVER ABORTED')
        ->assertFailed();
});

test('evidence model rejects tampering and missing evidence cannot activate a legacy tenant', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->assertSuccessful();

    $tenant = Tenant::query()->findOrFail('copy-alpha');
    $copy = $tenant->dataCopy()->firstOrFail();
    $record = $copy->cutoverEvidence()->firstOrFail();
    $evidence = $record->evidence;
    $evidence['data']['source_counts']['products'] = 999;
    expect(fn () => $record->forceFill(['evidence' => $evidence])->save())
        ->toThrow(LogicException::class);
    DB::connection('central')->table('tenant_data_copies')
        ->where('id', $copy->getKey())
        ->update(['cutover_evidence_id' => null]);
    $tenant->forceFill(['status' => 'inactive'])->save();

    expect(fn () => $tenant->fresh()->activate())->toThrow(DomainException::class);
});

test('signed evidence survives two rotations only while its key remains retained', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->assertSuccessful();

    $tenant = Tenant::query()->findOrFail('copy-alpha');
    $oldId = (string) config('tenancy.cutover_evidence.current_key_id');
    $oldKey = (string) config('tenancy.cutover_evidence.current_key');
    $v2 = base64_encode(str_repeat('2', 32));
    $v3 = base64_encode(str_repeat('3', 32));

    config()->set('tenancy.cutover_evidence.current_key_id', 'test-v2');
    config()->set('tenancy.cutover_evidence.current_key', $v2);
    config()->set('tenancy.cutover_evidence.previous_key_id', $oldId);
    config()->set('tenancy.cutover_evidence.previous_key', $oldKey);
    expect($tenant->fresh()->isReadyForActivation())->toBeTrue();

    config()->set('tenancy.cutover_evidence.current_key_id', 'test-v3');
    config()->set('tenancy.cutover_evidence.current_key', $v3);
    config()->set('tenancy.cutover_evidence.previous_key_id', 'test-v2');
    config()->set('tenancy.cutover_evidence.previous_key', $v2);
    config()->set('tenancy.cutover_evidence.retained_keys', [$oldId => $oldKey]);
    expect($tenant->fresh()->isReadyForActivation())->toBeTrue();

    config()->set('tenancy.cutover_evidence.retained_keys', []);
    expect($tenant->fresh()->isReadyForActivation())->toBeFalse();
});

test('stale schema deployment blocks readiness until live deployment evidence is refreshed', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->assertSuccessful();

    $tenant = Tenant::query()->findOrFail('copy-alpha');
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $record = $tenant->dataCopy()->firstOrFail()->cutoverEvidence()->firstOrFail();
    $recordDigest = (string) $record->digest;
    $recordId = (string) $record->getKey();
    expect($tenant->isReadyForActivation())->toBeTrue();

    DB::connection('central')->table('tenant_schema_deployments')
        ->where('tenant_id', $tenant->getTenantKey())
        ->update(['migration_content_digest' => str_repeat('0', 64)]);

    expect($tenant->fresh()->isReadyForActivation())->toBeFalse();

    app(TenantSchemaDeploymentRecorder::class)->record(
        $tenant->fresh(),
        $attempt->fresh(),
    );

    $unchangedRecord = TenantCopyEvidence::query()->findOrFail($recordId);
    expect($tenant->fresh()->isReadyForActivation())->toBeTrue()
        ->and((string) $unchangedRecord->digest)->toBe($recordDigest)
        ->and(TenantCopyEvidence::query()->count())->toBe(1);
});

test('domain removal cross pointer and malformed signed evidence each block readiness', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--all' => true])
        ->assertSuccessful();

    $alpha = Tenant::query()->findOrFail('copy-alpha');
    $beta = Tenant::query()->findOrFail('copy-beta');
    $alphaCopy = $alpha->dataCopy()->firstOrFail();
    $alphaEvidence = $alphaCopy->cutoverEvidence()->firstOrFail();
    $betaEvidence = $beta->dataCopy()->firstOrFail()->cutoverEvidence()->firstOrFail();
    expect($alpha->isReadyForActivation())->toBeTrue();

    $domain = $alpha->domains()->firstOrFail();
    $domainName = (string) $domain->domain;
    $domain->delete();
    expect($alpha->fresh()->isReadyForActivation())->toBeFalse();
    $alpha->domains()->create(['domain' => $domainName]);
    expect($alpha->fresh()->isReadyForActivation())->toBeTrue();

    DB::connection('central')->table('tenant_data_copies')
        ->where('id', $alphaCopy->getKey())
        ->update(['cutover_evidence_id' => $betaEvidence->getKey()]);
    expect($alpha->fresh()->isReadyForActivation())->toBeFalse();

    DB::connection('central')->table('tenant_data_copies')
        ->where('id', $alphaCopy->getKey())
        ->update(['cutover_evidence_id' => $alphaEvidence->getKey()]);
    expect($alpha->fresh()->isReadyForActivation())->toBeTrue();

    DB::connection('central')->table('tenant_cutover_evidences')
        ->where('id', $alphaEvidence->getKey())
        ->update(['evidence' => json_encode(['malformed' => true], JSON_THROW_ON_ERROR)]);
    expect($alpha->fresh()->isReadyForActivation())->toBeFalse();
});

test('same generation evidence recording is canonical and idempotent', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->assertSuccessful();

    $tenant = Tenant::query()->findOrFail('copy-alpha');
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $record = $tenant->dataCopy()->firstOrFail()->cutoverEvidence()->firstOrFail();
    $reordered = array_reverse($record->evidence, true);

    expect(app(CutoverEvidenceAuthenticator::class)->record($tenant, $attempt, $reordered)->getKey())
        ->toBe($record->getKey())
        ->and(TenantCopyEvidence::query()->count())->toBe(1);
});

test('retry after verified preserves old evidence and advances to a new generation record', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->assertSuccessful();

    $tenant = Tenant::query()->findOrFail('copy-alpha');
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $copy = $tenant->dataCopy()->firstOrFail();
    $oldRecord = $copy->cutoverEvidence()->firstOrFail();
    $oldEvidence = $oldRecord->evidence;
    $oldDigest = (string) $oldRecord->digest;

    DB::connection('central')->table('tenant_provisioning_attempts')
        ->where('id', $attempt->getKey())
        ->update([
            'state' => ProvisioningAttemptState::Failed->value,
            'error_code' => ProvisioningErrorCode::VerificationFailed->value,
            'failed_at' => now(),
            'completed_at' => null,
        ]);
    DB::connection('central')->table('tenant_data_copies')
        ->where('id', $copy->getKey())
        ->update([
            'status' => 'failed',
            'error' => ProvisioningErrorCode::VerificationFailed->safeMessage(),
            'failed_at' => now(),
            'completed_at' => null,
        ]);
    DB::connection('central')->table('tenants')
        ->where('id', $tenant->getTenantKey())
        ->update([
            'status' => 'failed',
            'provisioned_at' => null,
        ]);

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--resume' => true,
    ])->assertSuccessful();

    $records = TenantCopyEvidence::query()
        ->where('provisioning_attempt_id', $attempt->getKey())
        ->orderBy('run_generation')
        ->get();
    $newCopy = $copy->fresh();

    expect($records)->toHaveCount(2)
        ->and($records->pluck('run_generation')->all())->toBe([1, 2])
        ->and((string) $records->first()->digest)->toBe($oldDigest)
        ->and($records->first()->evidence)->toBe($oldEvidence)
        ->and((string) $newCopy->cutover_evidence_id)->toBe((string) $records->last()->getKey())
        ->and($newCopy->status)->toBe('completed')
        ->and($tenant->fresh()->isReadyForActivation())->toBeTrue();
});

test('rollback_guard refuses to remove any evidence linked schema before changing the schema', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->assertSuccessful();

    $latestMigration = require database_path(
        'migrations/2026_07_27_000030_create_tenant_schema_deployments_table.php',
    );

    expect(fn () => $latestMigration->down())->toThrow(LogicException::class)
        ->and(Schema::connection('central')->hasTable('tenant_schema_deployments'))->toBeTrue()
        ->and(Schema::connection('central')->hasTable('tenant_cutover_evidences'))->toBeTrue()
        ->and(Schema::connection('central')->hasColumn(
            'tenant_data_copies',
            'cutover_evidence_id',
        ))->toBeTrue()
        ->and(TenantCopyEvidence::query()->count())->toBe(1);
});

test('auto increment probe failure restores the pre-probe sequence', function (): void {
    copyTestEnterMaintenanceMode();
    copyTestCreateFailedMigratedLifecycle('copy-alpha');
    $beforeFailure = copyTestAutoIncrementMap('copy-alpha');
    copyTestTenantStatement('copy-alpha', <<<'SQL'
        ALTER TABLE `categories`
        ADD CONSTRAINT `copy_fail_auto_probe`
        CHECK (`name` NOT LIKE 'cutover-probe-%')
        SQL);

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--resume' => true,
    ])->assertFailed();

    expect(copyTestAutoIncrementMap('copy-alpha'))->toBe($beforeFailure);
    $beforeRetry = copyTestAutoIncrementMap('copy-alpha');
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--resume' => true,
    ])->assertFailed();

    expect(copyTestAutoIncrementMap('copy-alpha'))->toBe($beforeRetry)
        ->and(TenantCopyEvidence::query()->count())->toBe(0);
});

function copyTestCreateLegacyCentralSchema(): void
{
    $paths = glob(database_path('migrations/tenant/2026_05_01_123*_create_*.php')) ?: [];
    sort($paths);

    foreach ($paths as $path) {
        $migration = require $path;
        $migration->up();
    }
}

function copyTestSeedLegacyCentralData(): void
{
    $db = DB::connection('central');
    $created = '2026-07-01 01:02:03';
    $updated = '2026-07-02 04:05:06';

    Tenant::query()->create([
        'id' => 'copy-alpha', 'shop_name' => 'Alpha Shop', 'owner_name' => 'Alpha Owner',
        'email' => 'alpha@example.test', 'status' => 'active',
    ]);
    Tenant::query()->create([
        'id' => 'copy-beta', 'shop_name' => 'Beta Shop', 'owner_name' => 'Beta Owner',
        'email' => 'beta@example.test', 'status' => 'active',
    ]);
    Tenant::query()->findOrFail('copy-alpha')->domains()->create([
        'domain' => 'copy-alpha.localhost',
    ]);
    Tenant::query()->findOrFail('copy-beta')->domains()->create([
        'domain' => 'copy-beta.localhost',
    ]);

    $db->table('users')->insert([
        ['id' => 1, 'tenant_id' => null, 'name' => 'Central Root', 'email' => 'root@example.test', 'email_verified_at' => null, 'password' => 'central-only', 'role' => 'super_admin', 'is_active' => 1, 'remember_token' => null, 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 101, 'tenant_id' => 'copy-alpha', 'name' => 'Alpha Admin', 'email' => 'alpha-admin@example.test', 'email_verified_at' => $created, 'password' => '$2y$04$Q4aodMxXQ3Bo1cfxryuAiOr7qkWwa1e.6PuazQmdgnMtFWSZKq8Ka', 'role' => 'shop_admin', 'is_active' => 1, 'remember_token' => null, 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 102, 'tenant_id' => 'copy-alpha', 'name' => 'Alpha Tech', 'email' => 'alpha-tech@example.test', 'email_verified_at' => null, 'password' => '$2y$04$8Akveu9pG3S5smBNx2ZJ1e0IqrD6fsJFMQmfvq6yl0lV.HdGOAIaa', 'role' => 'technician', 'is_active' => 0, 'remember_token' => 'remember-alpha', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 201, 'tenant_id' => 'copy-beta', 'name' => 'Beta Admin', 'email' => 'beta-admin@example.test', 'email_verified_at' => null, 'password' => '$2y$04$Tx7uBUiIFmrrNiKiHWCqGe5g8ciOCIyiaE4VYBuj7sWkYEYYwlv6K', 'role' => 'shop_admin', 'is_active' => 1, 'remember_token' => null, 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('categories')->insert([
        ['id' => 1101, 'tenant_id' => 'copy-alpha', 'name' => 'Alpha Electrical', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 1102, 'tenant_id' => 'copy-alpha', 'name' => 'Alpha Tools', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 2101, 'tenant_id' => 'copy-beta', 'name' => 'Beta Electrical', 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('customers')->insert([
        ['id' => 1201, 'tenant_id' => 'copy-alpha', 'name' => 'Alpha Customer', 'contact_number' => null, 'email' => 'customer-alpha@example.test', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 2201, 'tenant_id' => 'copy-beta', 'name' => 'Beta Customer', 'contact_number' => '09170000000', 'email' => null, 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('products')->insert([
        ['id' => 1301, 'tenant_id' => 'copy-alpha', 'category_id' => 1101, 'sku' => 'A-001', 'name' => 'Alpha Cable', 'price' => '1234.50', 'cost' => '1000.25', 'stock' => 7, 'low_stock_threshold' => 2, 'uom' => 'meter', 'alt_uom' => null, 'alt_factor' => '1.25', 'alt_price' => null, 'is_active' => 1, 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 1302, 'tenant_id' => 'copy-alpha', 'category_id' => null, 'sku' => null, 'name' => 'Alpha Misc', 'price' => '0.10', 'cost' => '0.00', 'stock' => 0, 'low_stock_threshold' => 0, 'uom' => null, 'alt_uom' => null, 'alt_factor' => '1.00', 'alt_price' => '0.20', 'is_active' => 0, 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 2301, 'tenant_id' => 'copy-beta', 'category_id' => 2101, 'sku' => 'B-001', 'name' => 'Beta Cable', 'price' => '99.99', 'cost' => '50.00', 'stock' => 3, 'low_stock_threshold' => 1, 'uom' => 'piece', 'alt_uom' => null, 'alt_factor' => '1.00', 'alt_price' => null, 'is_active' => 1, 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('quotations')->insert([
        ['id' => 1401, 'tenant_id' => 'copy-alpha', 'customer_id' => 1201, 'created_by' => 101, 'quote_no' => 'A-Q-1', 'subtotal' => '10.00', 'discount_amount' => '0.50', 'labor_amount' => '1.25', 'total_amount' => '10.75', 'status' => 'converted', 'converted_sale_id' => 1601, 'notes' => null, 'terms' => 'cash', 'valid_until' => '2026-07-31', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 1402, 'tenant_id' => 'copy-alpha', 'customer_id' => null, 'created_by' => 101, 'quote_no' => 'A-Q-2', 'subtotal' => '20.00', 'discount_amount' => '0.00', 'labor_amount' => '0.00', 'total_amount' => '20.00', 'status' => 'converted', 'converted_sale_id' => 1602, 'notes' => 'second', 'terms' => null, 'valid_until' => null, 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 2401, 'tenant_id' => 'copy-beta', 'customer_id' => 2201, 'created_by' => 201, 'quote_no' => 'B-Q-1', 'subtotal' => '30.00', 'discount_amount' => '0.00', 'labor_amount' => '0.00', 'total_amount' => '30.00', 'status' => 'draft', 'converted_sale_id' => null, 'notes' => null, 'terms' => null, 'valid_until' => null, 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('quotation_items')->insert([
        ['id' => 1501, 'quotation_id' => 1401, 'product_id' => 1301, 'name' => 'Cable snapshot', 'uom' => 'meter', 'unit_price' => '10.00', 'quantity' => 1, 'line_total' => '10.00', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 1502, 'quotation_id' => 1402, 'product_id' => null, 'name' => 'Custom', 'uom' => null, 'unit_price' => '20.00', 'quantity' => 1, 'line_total' => '20.00', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 2501, 'quotation_id' => 2401, 'product_id' => 2301, 'name' => 'Beta snapshot', 'uom' => 'piece', 'unit_price' => '30.00', 'quantity' => 1, 'line_total' => '30.00', 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('sales')->insert([
        ['id' => 1601, 'tenant_id' => 'copy-alpha', 'cashier_id' => 101, 'customer_id' => 1201, 'quotation_id' => 1401, 'subtotal' => '10.00', 'discount_amount' => '0.50', 'vat_amount' => '0.00', 'total_amount' => '9.50', 'amount_paid' => '10.00', 'change_amount' => '0.50', 'payment_method' => 'cash', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 1602, 'tenant_id' => 'copy-alpha', 'cashier_id' => 101, 'customer_id' => null, 'quotation_id' => 1402, 'subtotal' => '20.00', 'discount_amount' => '0.00', 'vat_amount' => '2.40', 'total_amount' => '22.40', 'amount_paid' => '22.40', 'change_amount' => '0.00', 'payment_method' => 'card', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 2601, 'tenant_id' => 'copy-beta', 'cashier_id' => 201, 'customer_id' => 2201, 'quotation_id' => null, 'subtotal' => '30.00', 'discount_amount' => '0.00', 'vat_amount' => '0.00', 'total_amount' => '30.00', 'amount_paid' => '30.00', 'change_amount' => '0.00', 'payment_method' => 'gcash', 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('sale_items')->insert([
        ['id' => 1701, 'sale_id' => 1601, 'product_id' => 1301, 'name' => 'Cable sale', 'uom' => 'meter', 'quantity' => 1, 'unit_price' => '10.00', 'line_total' => '10.00', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 1702, 'sale_id' => 1602, 'product_id' => null, 'name' => 'Custom sale', 'uom' => null, 'quantity' => 2, 'unit_price' => '10.00', 'line_total' => '20.00', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 2701, 'sale_id' => 2601, 'product_id' => 2301, 'name' => 'Beta sale', 'uom' => 'piece', 'quantity' => 1, 'unit_price' => '30.00', 'line_total' => '30.00', 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('repair_jobs')->insert([
        ['id' => 1801, 'tenant_id' => 'copy-alpha', 'technician_id' => 102, 'customer_id' => 1201, 'device' => 'Router', 'issue_description' => null, 'status' => 'completed', 'estimated_cost' => '125.75', 'final_cost' => null, 'technician_notes' => 'done', 'completed_at' => $updated, 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 2801, 'tenant_id' => 'copy-beta', 'technician_id' => 201, 'customer_id' => null, 'device' => 'Switch', 'issue_description' => 'offline', 'status' => 'pending', 'estimated_cost' => null, 'final_cost' => null, 'technician_notes' => null, 'completed_at' => null, 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('repair_items')->insert([
        ['id' => 1901, 'repair_job_id' => 1801, 'product_id' => 1301, 'custom_item_name' => null, 'quantity' => 1, 'unit_price' => '12.25', 'line_total' => '12.25', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 2901, 'repair_job_id' => 2801, 'product_id' => null, 'custom_item_name' => 'Beta custom', 'quantity' => 2, 'unit_price' => '5.00', 'line_total' => '10.00', 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('stock_logs')->insert([
        ['id' => 2001, 'tenant_id' => 'copy-alpha', 'product_id' => 1301, 'action_by' => 101, 'old_stock' => 10, 'new_stock' => 7, 'qty_changed' => -3, 'action_type' => 'sale', 'note' => null, 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 3001, 'tenant_id' => 'copy-beta', 'product_id' => 2301, 'action_by' => 201, 'old_stock' => 2, 'new_stock' => 3, 'qty_changed' => 1, 'action_type' => 'restock', 'note' => 'one', 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('packages')->insert([
        ['id' => 3101, 'tenant_id' => 'copy-alpha', 'code' => null, 'name' => 'Alpha Bundle', 'price' => '15.55', 'notes' => null, 'is_active' => 1, 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 4101, 'tenant_id' => 'copy-beta', 'code' => 'BUNDLE-B', 'name' => 'Beta Bundle', 'price' => '25.00', 'notes' => 'beta', 'is_active' => 0, 'created_at' => $created, 'updated_at' => $updated],
    ]);
    $db->table('package_items')->insert([
        ['id' => 3201, 'package_id' => 3101, 'product_id' => 1301, 'quantity' => '1.50', 'unit_price' => '10.00', 'line_total' => '15.00', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 4201, 'package_id' => 4101, 'product_id' => 2301, 'quantity' => '2.00', 'unit_price' => '12.50', 'line_total' => '25.00', 'created_at' => $created, 'updated_at' => $updated],
    ]);
}

function copyTestProvisionDestination(string $tenantId): void
{
    $tenant = Tenant::query()->findOrFail($tenantId);
    $manager = app(SafeMySqlDatabaseManager::class);
    $manager->setConnection('tenant_provisioner');

    if (! $manager->databaseExists($tenant->database()->getName())) {
        $manager->createDatabase($tenant);
    }

    app(TenantMigrationRunner::class)->migrate($tenant);
}

function copyTestEnterMaintenanceMode(): void
{
    app(MaintenanceMode::class)->activate([
        'time' => time(),
        'retry' => null,
        'refresh' => null,
        'secret' => null,
        'status' => 503,
        'template' => null,
        'redirect' => null,
    ]);
}

function copyTestEndTenancy(): void
{
    if (function_exists('tenancy') && tenancy()->initialized) {
        tenancy()->end();
    }

    DB::purge('tenant');
}

function copyTestDropDestinationDatabases(): void
{
    assertDestructiveTestEnvironment();
    copyTestEndTenancy();

    foreach (['copy-alpha', 'copy-beta'] as $tenantId) {
        $quoted = quoteTestTenantDatabase(copyTestDatabaseName($tenantId));
        DB::connection('tenant_provisioner')->statement("DROP DATABASE IF EXISTS {$quoted}");
    }
}

function copyTestDatabaseName(string $tenantId): string
{
    return MySqlTenantIdentifier::databaseNameFor(new Tenant(['id' => $tenantId]));
}

function copyTestDatabaseExists(string $tenantId): bool
{
    return DB::connection('tenant_provisioner')->table('information_schema.schemata')
        ->where('schema_name', copyTestDatabaseName($tenantId))
        ->exists();
}

function copyTestInTenant(string $tenantId, Closure $callback): mixed
{
    copyTestEndTenancy();
    $original = config('database.connections.tenant');
    $connection = config('database.connections.tenant_migration');
    unset($connection['url']);
    $connection['database'] = copyTestDatabaseName($tenantId);
    config()->set('database.connections.tenant', $connection);
    DB::purge('tenant');

    try {
        $target = DB::connection('tenant');
        $target->disableQueryLog();
        expect(MySqlConnectionTarget::matches(
            $target,
            'tenant',
            copyTestDatabaseName($tenantId),
        ))->toBeTrue();

        return $callback();
    } finally {
        DB::purge('tenant');
        config()->set('database.connections.tenant', $original);
    }
}

/** @param string|list<string> $sql */
function copyTestTenantStatement(string $tenantId, string|array $sql): void
{
    $connectionName = 'copy_test_admin';
    $original = config("database.connections.{$connectionName}");
    $connection = config('database.connections.tenant_provisioner');
    unset($connection['url']);
    $connection['database'] = copyTestDatabaseName($tenantId);
    config()->set("database.connections.{$connectionName}", $connection);
    DB::purge($connectionName);

    try {
        $target = DB::connection($connectionName);
        $target->disableQueryLog();
        expect(MySqlConnectionTarget::matches(
            $target,
            $connectionName,
            copyTestDatabaseName($tenantId),
        ))->toBeTrue();
        foreach ((array) $sql as $statement) {
            $target->unprepared($statement);
        }
    } finally {
        DB::purge($connectionName);
        config()->set("database.connections.{$connectionName}", $original);
    }
}

function copyTestCreateFailedMigratedLifecycle(string $tenantId): void
{
    $runtimeAccountHost = config('tenancy.runtime_account_host');
    config()->set('tenancy.runtime_account_host', '');

    try {
        expect(Artisan::call('tenancy:copy-central-data', [
            '--tenant' => [$tenantId],
        ]))->toBe(Command::FAILURE);
    } finally {
        config()->set('tenancy.runtime_account_host', $runtimeAccountHost);
    }

    $tenant = Tenant::query()->findOrFail($tenantId);
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();

    expect($attempt->state)->toBe(ProvisioningAttemptState::Failed)
        ->and($attempt->stage)->toBe(ProvisioningStage::Migrated)
        ->and(copyTestDatabaseExists($tenantId))->toBeTrue();
}

function copyTestTenantIds(string $tenantId, string $table): array
{
    return copyTestInTenant(
        $tenantId,
        fn (): array => DB::connection('tenant')->table($table)->orderBy('id')->pluck('id')->all(),
    );
}

function copyTestTenantValue(string $tenantId, string $table, int $id, string $column): mixed
{
    return copyTestInTenant(
        $tenantId,
        fn (): mixed => DB::connection('tenant')->table($table)->where('id', $id)->value($column),
    );
}

function copyTestLegacySourceDigest(): string
{
    $payload = [];

    foreach (app(TenantCopyManifest::class)->tables() as $table) {
        $payload[$table] = DB::connection('central')->table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
}

function copyTestTargetDigest(string $tenantId): string
{
    return copyTestInTenant($tenantId, function (): string {
        $payload = [];
        $tables = array_merge(
            app(TenantCopyManifest::class)->tables(),
            ['sessions', 'password_reset_tokens'],
        );

        foreach ($tables as $table) {
            $orderColumn = $table === 'password_reset_tokens' ? 'email' : 'id';
            $payload[$table] = DB::connection('tenant')->table($table)
                ->orderBy($orderColumn)
                ->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    });
}

/** @return array<string, int> */
function copyTestAutoIncrementMap(string $tenantId): array
{
    return copyTestInTenant($tenantId, function () use ($tenantId): array {
        $database = copyTestDatabaseName($tenantId);
        $values = [];

        foreach (app(TenantCopyManifest::class)->tables() as $table) {
            $metadata = DB::connection('tenant')->selectOne(
                'SELECT AUTO_INCREMENT AS next_id FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$database, $table],
            );
            $values[$table] = (int) ($metadata->next_id ?? 0);
        }

        return $values;
    });
}

function copyTestIndependentPdo(): PDO
{
    $config = config('database.connections.central');
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        $config['host'],
        $config['port'],
        $config['database'],
        $config['charset'],
    );

    return new PDO($dsn, $config['username'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
}

function copyTestRuntimePdo(
    Tenant $tenant,
    TenantDatabaseCredential $credential,
): PDO {
    $config = config('database.connections.tenant_template');
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        $config['host'],
        $config['port'],
        MySqlTenantIdentifier::databaseNameFor($tenant),
        $config['charset'],
    );

    return new PDO(
        $dsn,
        (string) $credential->runtime_username,
        (string) $credential->runtime_password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ],
    );
}

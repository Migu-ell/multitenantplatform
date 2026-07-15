<?php

use App\Models\Tenant;
use App\Models\TenantDataCopy;
use App\Services\Tenancy\TenantCopyManifest;
use App\Services\Tenancy\TenantCopyPreflight;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Stancl\Tenancy\Contracts\TenantDatabaseManager;
use Stancl\Tenancy\Database\DatabaseManager;
use Stancl\Tenancy\DatabaseConfig;
use Stancl\Tenancy\Jobs\CreateDatabase;

/**
 * These are deliberately real MySQL integration tests. The targeted test command
 * runs them against a disposable Compose project, never a developer/live database.
 */
beforeEach(function (): void {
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
    copyTestEndTenancy();
    app(MaintenanceMode::class)->deactivate();
    copyTestDropDestinationDatabases();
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
        ->expectsOutputToContain('stop every queue worker and scheduler process')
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
        ->toBe('quotations.converted_sale_id');
});

test('dry run verifies an existing destination and performs zero writes', function (): void {
    copyTestProvisionDestination('copy-alpha');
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

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--dry-run' => true,
    ])
        ->expectsOutputToContain('VERIFIED')
        ->assertSuccessful();

    expect(copyTestLegacySourceDigest())->toBe($sourceBefore)
        ->and(copyTestTargetDigest('copy-alpha'))->toBe($targetBefore)
        ->and(TenantDataCopy::query()->count())->toBe(0)
        ->and(copyTestDatabaseExists('copy-beta'))->toBeFalse();
});

test('cross tenant references abort before checkpoint or destination provisioning', function (): void {
    DB::connection('central')->table('products')->where('id', 1301)->update(['category_id' => 2101]);
    $sourceBefore = copyTestLegacySourceDigest();
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->expectsOutputToContain('cross-tenant [products.category_id] reference')
        ->assertFailed();

    expect(copyTestDatabaseExists('copy-alpha'))->toBeFalse()
        ->and(TenantDataCopy::query()->count())->toBe(0)
        ->and(copyTestLegacySourceDigest())->toBe($sourceBefore);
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
        ->expectsOutputToContain('orphaned [quotation_items] rows')
        ->assertFailed();

    expect(copyTestDatabaseExists('copy-alpha'))->toBeFalse()
        ->and(TenantDataCopy::query()->count())->toBe(0)
        ->and(copyTestLegacySourceDigest())->toBe($sourceBefore);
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
        ->and(TenantDataCopy::query()->where('status', 'completed')->count())->toBe(2);

    copyTestInTenant('copy-alpha', function (): void {
        $product = (array) DB::connection('tenant')->table('products')->find(1301);
        $user = (array) DB::connection('tenant')->table('users')->find(101);
        $quotation = (array) DB::connection('tenant')->table('quotations')->find(1401);

        expect(DB::connection('tenant')->table('products')->orderBy('id')->pluck('id')->all())->toBe([1301, 1302])
            ->and($product['price'])->toBe('1234.50')
            ->and($product['alt_price'])->toBeNull()
            ->and($product['created_at'])->toBe('2026-07-01 01:02:03')
            ->and($user['password'])->toBe('$2y$04$fixture.alpha.hash')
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

test('a failed table chunk resumes from its verified checkpoint', function (): void {
    copyTestProvisionDestination('copy-alpha');
    copyTestTenantStatement('copy-alpha', <<<'SQL'
        CREATE TRIGGER copy_fail_product BEFORE INSERT ON products
        FOR EACH ROW
        BEGIN
            IF NEW.id = 1302 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected product chunk failure';
            END IF;
        END
        SQL);
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--chunk' => 1,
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
        ->and($copy->attempt)->toBe(2)
        ->and(copyTestTenantIds('copy-alpha', 'products'))->toBe([1301, 1302]);
});

test('the deferred converted sale phase has its own resumable checkpoint', function (): void {
    copyTestProvisionDestination('copy-alpha');
    copyTestTenantStatement('copy-alpha', <<<'SQL'
        CREATE TRIGGER copy_fail_conversion BEFORE UPDATE ON quotations
        FOR EACH ROW
        BEGIN
            IF NEW.id = 1402 AND NEW.converted_sale_id IS NOT NULL THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected conversion chunk failure';
            END IF;
        END
        SQL);
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--chunk' => 1,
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

test('force clears authentication artifacts and target data only for the selected tenant', function (): void {
    copyTestEnterMaintenanceMode();
    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha', 'copy-beta'],
    ])->assertSuccessful();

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
    DB::connection('central')->table('categories')->where('id', 1101)->update(['name' => 'Source renamed']);
    $sourceBeforeForce = copyTestLegacySourceDigest();

    $this->artisan('tenancy:copy-central-data', [
        '--tenant' => ['copy-alpha'],
        '--force' => true,
    ])->assertSuccessful();

    copyTestInTenant('copy-alpha', function (): void {
        expect(DB::connection('tenant')->table('sessions')->count())->toBe(0)
            ->and(DB::connection('tenant')->table('password_reset_tokens')->count())->toBe(0)
            ->and(DB::connection('tenant')->table('categories')->where('id', 9998)->exists())->toBeFalse()
            ->and(DB::connection('tenant')->table('categories')->where('id', 1101)->value('name'))->toBe('Source renamed');
    });

    expect(copyTestTargetDigest('copy-beta'))->toBe($betaBefore)
        ->and(copyTestLegacySourceDigest())->toBe($sourceBeforeForce);
});

test('an independent mysql advisory lock prevents a concurrent copy', function (): void {
    $tenantId = 'copy-alpha';
    $lockName = 'tenant-copy:'.substr(hash('sha256', $tenantId), 0, 52);
    $pdo = copyTestIndependentPdo();
    $statement = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $statement->execute([$lockName]);
    expect((int) $statement->fetchColumn())->toBe(1);
    copyTestEnterMaintenanceMode();

    try {
        $this->artisan('tenancy:copy-central-data', ['--tenant' => [$tenantId]])
            ->expectsOutputToContain('Another copy is already running for this tenant')
            ->assertFailed();
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }

    expect(copyTestDatabaseExists($tenantId))->toBeFalse()
        ->and(TenantDataCopy::query()->count())->toBe(0);
});

test('a row count mismatch can never be marked completed', function (): void {
    copyTestProvisionDestination('copy-alpha');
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
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->expectsOutputToContain('row counts differ')
        ->assertFailed();

    $copy = TenantDataCopy::query()->where('tenant_id', 'copy-alpha')->firstOrFail();
    expect($copy->status)->toBe('failed')
        ->and($copy->verified_at)->toBeNull()
        ->and($copy->completed_at)->toBeNull();
});

test('a checksum mismatch can never be marked completed', function (): void {
    copyTestProvisionDestination('copy-alpha');
    copyTestTenantStatement('copy-alpha', <<<'SQL'
        CREATE TRIGGER copy_corrupt_product BEFORE INSERT ON products
        FOR EACH ROW
        BEGIN
            IF NEW.id = 1301 THEN
                SET NEW.name = CONCAT(NEW.name, '-corrupt');
            END IF;
        END
        SQL);
    copyTestEnterMaintenanceMode();

    $this->artisan('tenancy:copy-central-data', ['--tenant' => ['copy-alpha']])
        ->expectsOutputToContain('checksums differ')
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
        ->expectsOutputToContain('Every central tenant has a completed, verified copy')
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

    $db->table('users')->insert([
        ['id' => 1, 'tenant_id' => null, 'name' => 'Central Root', 'email' => 'root@example.test', 'email_verified_at' => null, 'password' => 'central-only', 'role' => 'super_admin', 'is_active' => 1, 'remember_token' => null, 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 101, 'tenant_id' => 'copy-alpha', 'name' => 'Alpha Admin', 'email' => 'alpha-admin@example.test', 'email_verified_at' => $created, 'password' => '$2y$04$fixture.alpha.hash', 'role' => 'shop_admin', 'is_active' => 1, 'remember_token' => null, 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 102, 'tenant_id' => 'copy-alpha', 'name' => 'Alpha Tech', 'email' => 'alpha-tech@example.test', 'email_verified_at' => null, 'password' => '$2y$04$fixture.tech.hash', 'role' => 'technician', 'is_active' => 0, 'remember_token' => 'remember-alpha', 'created_at' => $created, 'updated_at' => $updated],
        ['id' => 201, 'tenant_id' => 'copy-beta', 'name' => 'Beta Admin', 'email' => 'beta-admin@example.test', 'email_verified_at' => null, 'password' => '$2y$04$fixture.beta.hash', 'role' => 'shop_admin', 'is_active' => 1, 'remember_token' => null, 'created_at' => $created, 'updated_at' => $updated],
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

    if (! $tenant->database()->manager()->databaseExists($tenant->database()->getName())) {
        (new CreateDatabase($tenant))->handle(app(DatabaseManager::class));
    }

    $exitCode = Artisan::call('tenants:migrate', [
        '--tenants' => [$tenantId],
        '--force' => true,
    ]);

    expect($exitCode)->toBe(Command::SUCCESS);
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
    copyTestEndTenancy();

    foreach (['copy-alpha', 'copy-beta'] as $tenantId) {
        $quoted = '`'.str_replace('`', '``', copyTestDatabaseName($tenantId)).'`';
        DB::connection('central')->statement("DROP DATABASE IF EXISTS {$quoted}");
    }
}

function copyTestDatabaseName(string $tenantId): string
{
    return config('tenancy.database.prefix').$tenantId.config('tenancy.database.suffix');
}

function copyTestDatabaseExists(string $tenantId): bool
{
    return DB::connection('central')->table('information_schema.schemata')
        ->where('schema_name', copyTestDatabaseName($tenantId))
        ->exists();
}

function copyTestInTenant(string $tenantId, Closure $callback): mixed
{
    copyTestEndTenancy();
    tenancy()->initialize(Tenant::query()->findOrFail($tenantId));

    try {
        return $callback();
    } finally {
        copyTestEndTenancy();
    }
}

function copyTestTenantStatement(string $tenantId, string $sql): void
{
    copyTestInTenant($tenantId, fn () => DB::connection('tenant')->unprepared($sql));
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

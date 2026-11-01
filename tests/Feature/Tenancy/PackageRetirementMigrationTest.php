<?php

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

afterEach(function (): void {
    app(MaintenanceMode::class)->deactivate();
});

test('fresh tenant omits retired packages and retains existing workflows and central recovery storage', function (): void {
    [$tenant] = packageRetirementTenant('fresh');
    $evidence = app(TenantMigrationRunner::class)->verify($tenant);

    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('packages'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('package_items'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('repair_jobs'))->toBeTrue()
        ->and(Schema::connection('tenant')->hasTable('historical_sales'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('historical_import_records'))->toBeTrue()
        ->and($evidence['schema_fingerprint'])->toMatch('/\A[a-f0-9]{64}\z/D');
    tenancy()->end();

    expect(Schema::connection('central')->hasTable('password_reset_tokens'))->toBeTrue()
        ->and($tenant->fresh()->isReadyForActivation())->toBeTrue();
});

test('existing tenant upgrade preserves native sale, item, stock and account data and attests the fresh schema', function (): void {
    [$fresh] = packageRetirementTenant('comparison');
    $freshFingerprint = app(TenantMigrationRunner::class)->verify($fresh)['schema_fingerprint'];
    [$tenant, $admin] = packageRetirementTenant('upgrade');
    $centralUsersBefore = DB::connection('central')->table('users')->count();

    initializeTestTenant($tenant);
    $product = Product::query()->create(['sku' => 'PKG-RETAIN', 'name' => 'Synthetic retained product', 'price' => '20.00', 'stock' => 7]);
    $sale = Sale::query()->create([
        'cashier_id' => $admin->id, 'subtotal' => '20.00', 'discount_amount' => '0.00',
        'vat_amount' => '0.00', 'total_amount' => '20.00', 'amount_paid' => '20.00',
        'change_amount' => '0.00', 'payment_method' => 'cash',
    ]);
    $item = SaleItem::query()->create([
        'sale_id' => $sale->id, 'product_id' => $product->id, 'name' => $product->name,
        'quantity' => 1, 'unit_price' => '20.00', 'line_total' => '20.00',
    ]);
    $stockLog = StockLog::query()->create([
        'product_id' => $product->id, 'action_by' => $admin->id, 'old_stock' => 6,
        'new_stock' => 7, 'qty_changed' => 1, 'action_type' => 'adjustment',
        'note' => 'Synthetic package retirement baseline',
    ]);
    tenancy()->end();

    packageRetirementMigratorConnection($tenant, function (): void {
        packageRetirementMigration()->down();
        expect(Schema::hasTable('packages'))->toBeTrue()
            ->and(Schema::hasTable('package_items'))->toBeTrue();
        DB::table('migrations')->where('migration', '2026_10_22_120846_retire_unused_package_tables')->delete();
    });
    DB::connection('central')->table('tenant_schema_deployments')
        ->where('tenant_id', $tenant->getTenantKey())
        ->update(['migration_content_digest' => str_repeat('0', 64)]);
    expect($tenant->fresh()->isReadyForActivation())->toBeFalse();

    app(MaintenanceMode::class)->activate([]);
    $this->artisan('tenancy:deploy-schema', ['--tenant' => [(string) $tenant->getTenantKey()]])
        ->expectsOutputToContain("DEPLOYED: tenant [{$tenant->getTenantKey()}] schema verified and attested")
        ->assertSuccessful();
    expect(app(TenantMigrationRunner::class)->verify($tenant)['schema_fingerprint'])->toBe($freshFingerprint)
        ->and($tenant->fresh()->isReadyForActivation())->toBeTrue()
        ->and(DB::connection('central')->table('users')->count())->toBe($centralUsersBefore)
        ->and(Schema::connection('central')->hasTable('password_reset_tokens'))->toBeTrue();

    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('packages'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('package_items'))->toBeFalse()
        ->and(Product::query()->findOrFail($product->id)->stock)->toBe(7)
        ->and(Sale::query()->findOrFail($sale->id)->total_amount)->toBe('20.00')
        ->and(SaleItem::query()->findOrFail($item->id)->product_id)->toBe($product->id)
        ->and(StockLog::query()->findOrFail($stockLog->id)->new_stock)->toBe(7)
        ->and(DB::connection('tenant')->table('users')->where('id', $admin->id)->exists())->toBeTrue();
    tenancy()->end();
});

test('retirement refuses existing package headers and orphan item rows before dropping either table', function (): void {
    [$tenant] = packageRetirementTenant('records');
    packageRetirementMigratorConnection($tenant, function (): void {
        $migration = packageRetirementMigration();
        $migration->down();
        DB::table('packages')->insert(['id' => 100, 'name' => 'Synthetic old package']);
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire package tables while package records exist.')
            ->and(Schema::hasTable('packages'))->toBeTrue()
            ->and(Schema::hasTable('package_items'))->toBeTrue()
            ->and(DB::table('packages')->where('id', 100)->value('name'))->toBe('Synthetic old package');
        DB::table('packages')->where('id', 100)->delete();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('package_items')->insert(['package_id' => 999, 'product_id' => 999]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire package tables while package records exist.')
            ->and(Schema::hasTable('packages'))->toBeTrue()
            ->and(Schema::hasTable('package_items'))->toBeTrue()
            ->and(DB::table('package_items')->where('package_id', 999)->count())->toBe(1);
    });
});

test('retirement refuses an unexpected external foreign key before dropping either table', function (): void {
    [$tenant] = packageRetirementTenant('external-fk');
    packageRetirementMigratorConnection($tenant, function (): void {
        $migration = packageRetirementMigration();
        $migration->down();
        Schema::create('synthetic_package_dependents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('package_id')->constrained('packages');
        });
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire package tables with external foreign key dependencies.')
            ->and(Schema::hasTable('packages'))->toBeTrue()
            ->and(Schema::hasTable('package_items'))->toBeTrue();
    });
});

test('empty rollback recreates the final package schema and retry is safe', function (): void {
    [$tenant] = packageRetirementTenant('roundtrip');
    packageRetirementMigratorConnection($tenant, function (): void {
        $migration = packageRetirementMigration();
        $migration->down();
        expect(Schema::hasColumn('packages', 'tenant_id'))->toBeFalse()
            ->and(Schema::hasColumn('packages', 'code'))->toBeTrue()
            ->and(Schema::hasColumn('package_items', 'line_total'))->toBeTrue();
        $foreignKeys = DB::select(<<<'SQL'
            SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE
            FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'package_items'
            ORDER BY CONSTRAINT_NAME
            SQL);
        expect(array_map(static fn (object $key): array => (array) $key, $foreignKeys))->toMatchArray([
            ['TABLE_NAME' => 'package_items', 'CONSTRAINT_NAME' => 'package_items_package_id_foreign', 'REFERENCED_TABLE_NAME' => 'packages', 'DELETE_RULE' => 'CASCADE'],
            ['TABLE_NAME' => 'package_items', 'CONSTRAINT_NAME' => 'package_items_product_id_foreign', 'REFERENCED_TABLE_NAME' => 'products', 'DELETE_RULE' => 'CASCADE'],
        ]);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot restore package tables over an existing table.');
        Schema::drop('package_items');
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot restore package tables over an existing table.');
        $migration->up();
        $migration->up();
        expect(Schema::hasTable('packages'))->toBeFalse()
            ->and(Schema::hasTable('package_items'))->toBeFalse();
    });
});

function packageRetirementTenant(string $purpose): array
{
    $suffix = Str::lower(Str::random(8));

    return provisionTestTenant("package_retirement_{$purpose}_{$suffix}", "package-retirement-{$purpose}-{$suffix}.test");
}

function packageRetirementMigration(): object
{
    return require database_path('migrations/tenant/2026_10_22_120846_retire_unused_package_tables.php');
}

function packageRetirementMigratorConnection(Tenant $tenant, callable $callback): mixed
{
    $name = 'tenant_migration';
    $original = config("database.connections.{$name}");
    $previousDefault = DB::getDefaultConnection();
    $connection = $original;
    unset($connection['url']);
    $connection['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);

    try {
        DB::purge($name);
        config()->set("database.connections.{$name}", $connection);
        DB::setDefaultConnection($name);

        return $callback();
    } finally {
        DB::setDefaultConnection($previousDefault);
        DB::purge($name);
        config()->set("database.connections.{$name}", $original);
    }
}

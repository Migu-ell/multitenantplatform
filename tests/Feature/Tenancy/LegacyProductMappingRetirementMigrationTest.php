<?php

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\ArchiveRetirementFixture as Archives;

afterEach(function (): void {
    app(MaintenanceMode::class)->deactivate();
});

test('fresh tenant omits legacy mappings and archives but retains import provenance', function (): void {
    [$tenant] = mappingRetirementTenant('fresh');
    $evidence = app(TenantMigrationRunner::class)->verify($tenant);
    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('legacy_product_mappings'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('historical_sales'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('historical_sale_items'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('historical_import_batches'))->toBeTrue()
        ->and(Schema::connection('tenant')->hasTable('historical_import_records'))->toBeTrue()
        ->and($evidence['schema_fingerprint'])->toMatch('/\A[a-f0-9]{64}\z/D');
    tenancy()->end();
    expect($tenant->fresh()->isReadyForActivation())->toBeTrue();
});

test('existing tenant upgrade preserves native sales and retained imported source fields', function (): void {
    [$fresh] = mappingRetirementTenant('comparison');
    $freshFingerprint = app(TenantMigrationRunner::class)->verify($fresh)['schema_fingerprint'];
    [$tenant, $admin] = mappingRetirementTenant('upgrade');
    Archives::restore($tenant);
    initializeTestTenant($tenant);
    $product = Product::query()->create(['sku' => 'MAP-RETAIN', 'name' => 'Synthetic product', 'price' => '20.00', 'stock' => 7]);
    $sale = Sale::query()->create([
        'cashier_id' => $admin->id, 'subtotal' => '20.00', 'discount_amount' => '0.00',
        'vat_amount' => '0.00', 'total_amount' => '20.00', 'amount_paid' => '20.00',
        'change_amount' => '0.00', 'payment_method' => 'cash',
    ]);
    $item = SaleItem::query()->create([
        'sale_id' => $sale->id, 'product_id' => $product->id, 'name' => 'Synthetic product',
        'quantity' => 1, 'unit_price' => '20.00', 'line_total' => '20.00',
    ]);
    $batchId = (string) Str::uuid();
    $db = DB::connection('tenant');
    $db->table('historical_import_batches')->insert([
        'id' => $batchId, 'actor_id' => $admin->id, 'kind' => 'sales', 'format' => 'synthetic',
        'source_system' => 'synthetic_archive', 'timezone' => 'Asia/Manila',
        'status' => 'completed', 'source_sha256' => hash('sha256', 'synthetic-source'),
    ]);
    $db->table('historical_import_records')->insert([
        'batch_id' => $batchId, 'kind' => 'sales', 'source_system' => 'synthetic_archive',
        'source_id' => 'receipt-1', 'payload_sha256' => hash('sha256', 'synthetic-receipt'),
        'target_id' => $sale->id, 'metadata' => json_encode(['source_product_id' => 'old-1'], JSON_THROW_ON_ERROR),
    ]);
    $recordBefore = (array) $db->table('historical_import_records')->where('batch_id', $batchId)->first();
    tenancy()->end();

    mappingRetirementMigratorConnection($tenant, function (): void {
        mappingRetirementMigration()->down();
        DB::table('migrations')->where('migration', '2026_10_25_132732_retire_unused_legacy_product_mappings_table')->delete();
        DB::table('migrations')->where('migration', Archives::MIGRATION)->delete();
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
        ->and($tenant->fresh()->isReadyForActivation())->toBeTrue();

    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('legacy_product_mappings'))->toBeFalse()
        ->and(Product::query()->findOrFail($product->id)->stock)->toBe(7)
        ->and(Sale::query()->findOrFail($sale->id)->total_amount)->toBe('20.00')
        ->and(SaleItem::query()->findOrFail($item->id)->product_id)->toBe($product->id)
        ->and(Schema::connection('tenant')->hasTable('historical_sales'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('historical_sale_items'))->toBeFalse()
        ->and((array) DB::connection('tenant')->table('historical_import_records')->where('batch_id', $batchId)->first())->toBe($recordBefore);
    tenancy()->end();
});

test('retirement refuses a mapping record and external inbound foreign key', function (): void {
    [$tenant] = mappingRetirementTenant('guarded');
    mappingRetirementMigratorConnection($tenant, function (): void {
        $migration = mappingRetirementMigration();
        $migration->down();
        DB::table('legacy_product_mappings')->insert([
            'source_system' => 'synthetic', 'source_product_id' => 'old-1', 'source_sku' => 'OLD-1',
        ]);
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire legacy product mappings while records exist.')
            ->and(Schema::hasTable('legacy_product_mappings'))->toBeTrue();
        DB::table('legacy_product_mappings')->delete();
        Schema::create('synthetic_mapping_dependents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mapping_id')->constrained('legacy_product_mappings');
        });
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire legacy product mappings with external foreign key dependencies.')
            ->and(Schema::hasTable('legacy_product_mappings'))->toBeTrue();
    });
});

test('empty rollback recreates only the mapping schema with unique identity and nullable product link', function (): void {
    [$tenant] = mappingRetirementTenant('roundtrip');
    Archives::restore($tenant);
    mappingRetirementMigratorConnection($tenant, function (): void {
        $migration = mappingRetirementMigration();
        $migration->down();
        expect(Schema::hasColumns('legacy_product_mappings', [
            'id', 'source_system', 'source_product_id', 'product_id', 'source_sku', 'created_at', 'updated_at',
        ]))->toBeTrue()
            ->and(Schema::hasTable('historical_sales'))->toBeTrue()
            ->and(Schema::hasTable('historical_sale_items'))->toBeTrue();
        $columns = collect(Schema::getColumns('legacy_product_mappings'))->keyBy('name');
        expect($columns['source_system']['type'])->toBe('varchar(64)')
            ->and($columns['source_product_id']['type'])->toBe('varchar(191)')
            ->and($columns['source_sku']['type'])->toBe('varchar(191)')
            ->and($columns['product_id']['nullable'])->toBeTrue();
        $indexes = collect(Schema::getIndexes('legacy_product_mappings'))->keyBy('name');
        expect($indexes['legacy_product_identity_unique']['unique'])->toBeTrue()
            ->and($indexes['legacy_product_identity_unique']['columns'])->toBe(['source_system', 'source_product_id']);
        $foreignKeys = DB::select(<<<'SQL'
            SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE
            FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'legacy_product_mappings'
            SQL);
        expect(array_map(static fn (object $key): array => (array) $key, $foreignKeys))->toBe([
            ['CONSTRAINT_NAME' => 'legacy_product_mappings_product_id_foreign', 'REFERENCED_TABLE_NAME' => 'products', 'DELETE_RULE' => 'SET NULL'],
        ]);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot restore legacy product mappings over an existing table.');
        $migration->up();
        $migration->up();
        expect(Schema::hasTable('legacy_product_mappings'))->toBeFalse()
            ->and(Schema::hasTable('historical_sales'))->toBeTrue()
            ->and(Schema::hasTable('historical_sale_items'))->toBeTrue();
    });
});

function mappingRetirementTenant(string $purpose): array
{
    $suffix = Str::lower(Str::random(8));

    return provisionTestTenant("mapping_retirement_{$purpose}_{$suffix}", "mapping-retirement-{$purpose}-{$suffix}.test");
}

function mappingRetirementMigration(): object
{
    return require database_path('migrations/tenant/2026_10_25_132732_retire_unused_legacy_product_mappings_table.php');
}

function mappingRetirementMigratorConnection(Tenant $tenant, callable $callback): mixed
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

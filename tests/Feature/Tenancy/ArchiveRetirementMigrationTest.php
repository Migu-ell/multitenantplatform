<?php

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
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

test('fresh tenant omits archive pair while retaining native sales and import provenance', function (): void {
    [$tenant] = archiveRetirementTenant('fresh');
    $fingerprint = app(TenantMigrationRunner::class)->verify($tenant)['schema_fingerprint'];
    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('historical_sales'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('historical_sale_items'))->toBeFalse()
        ->and(count(Schema::connection('tenant')->getTables()))->toBe(23)
        ->and(Schema::connection('tenant')->hasTable('sales'))->toBeTrue()
        ->and(Schema::connection('tenant')->hasTable('historical_import_batches'))->toBeTrue()
        ->and(Schema::connection('tenant')->hasTable('historical_import_records'))->toBeTrue()
        ->and($fingerprint)->toMatch('/\A[a-f0-9]{64}\z/D');
    tenancy()->end();
    expect($tenant->fresh()->isReadyForActivation())->toBeTrue();
});

test('empty old archive pair upgrades with native business rows and provenance unchanged', function (): void {
    [$fresh] = archiveRetirementTenant('comparison');
    $freshFingerprint = app(TenantMigrationRunner::class)->verify($fresh)['schema_fingerprint'];
    [$tenant, $admin] = archiveRetirementTenant('upgrade');
    initializeTestTenant($tenant);
    $product = Product::query()->create(['sku' => 'ARCHIVE-RETAIN', 'name' => 'Synthetic product', 'price' => '20.00', 'stock' => 7]);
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
    DB::connection('tenant')->table('historical_import_batches')->insert([
        'id' => $batchId, 'actor_id' => $admin->id, 'kind' => 'sales', 'format' => 'synthetic',
        'source_system' => 'synthetic_archive', 'timezone' => 'Asia/Manila',
        'status' => 'completed', 'source_sha256' => hash('sha256', 'synthetic-source'),
    ]);
    DB::connection('tenant')->table('historical_import_records')->insert([
        'batch_id' => $batchId, 'kind' => 'sales', 'source_system' => 'synthetic_archive',
        'source_id' => 'receipt-1', 'payload_sha256' => hash('sha256', 'synthetic-receipt'),
        'target_id' => $sale->id, 'metadata' => json_encode(['source_product_id' => 'old-1'], JSON_THROW_ON_ERROR),
    ]);
    $recordBefore = (array) DB::connection('tenant')->table('historical_import_records')->where('batch_id', $batchId)->first();
    tenancy()->end();

    Archives::restore($tenant);
    Archives::withConnection($tenant, function (): void {
        expect(Schema::hasTable('historical_sales'))->toBeTrue()
            ->and(Schema::hasTable('historical_sale_items'))->toBeTrue();
        DB::table('migrations')->where('migration', Archives::MIGRATION)->delete();
    });
    DB::connection('central')->table('tenant_schema_deployments')
        ->where('tenant_id', $tenant->getTenantKey())->update(['migration_content_digest' => str_repeat('0', 64)]);
    expect($tenant->fresh()->isReadyForActivation())->toBeFalse();
    app(MaintenanceMode::class)->activate([]);
    $this->artisan('tenancy:deploy-schema', ['--tenant' => [(string) $tenant->getTenantKey()]])
        ->expectsOutputToContain("DEPLOYED: tenant [{$tenant->getTenantKey()}] schema verified and attested")
        ->assertSuccessful();
    expect(app(TenantMigrationRunner::class)->verify($tenant)['schema_fingerprint'])->toBe($freshFingerprint)
        ->and($tenant->fresh()->isReadyForActivation())->toBeTrue();
    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('historical_sales'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('historical_sale_items'))->toBeFalse()
        ->and(Product::query()->findOrFail($product->id)->stock)->toBe(7)
        ->and(Sale::query()->findOrFail($sale->id)->total_amount)->toBe('20.00')
        ->and(SaleItem::query()->findOrFail($item->id)->product_id)->toBe($product->id)
        ->and(DB::connection('tenant')->table('users')->where('id', $admin->id)->exists())->toBeTrue()
        ->and((array) DB::connection('tenant')->table('historical_import_records')->where('batch_id', $batchId)->first())->toBe($recordBefore);
    tenancy()->end();
});

test('retirement refuses a nonempty header or orphan line before dropping either table', function (): void {
    [$tenant, $admin] = archiveRetirementTenant('rows');
    Archives::restore($tenant);
    Archives::withConnection($tenant, function () use ($admin): void {
        $migration = Archives::migration();
        $batchId = (string) Str::uuid();
        DB::table('historical_import_batches')->insert([
            'id' => $batchId, 'actor_id' => $admin->id, 'kind' => 'sales', 'format' => 'synthetic',
            'source_system' => 'synthetic_archive', 'timezone' => 'Asia/Manila',
            'status' => 'completed', 'source_sha256' => hash('sha256', 'synthetic-source'),
        ]);
        $headerId = DB::table('historical_sales')->insertGetId([
            'batch_id' => $batchId, 'source_system' => 'synthetic', 'source_sale_id' => 'one',
            'payload_sha256' => str_repeat('a', 64), 'sold_at' => '2026-10-01 00:00:00',
            'source_timestamp' => '2026-10-01T08:00:00+08:00', 'currency' => 'PHP',
        ]);
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire historical archives while records exist.')
            ->and(Schema::hasTable('historical_sales'))->toBeTrue()
            ->and(Schema::hasTable('historical_sale_items'))->toBeTrue();
        DB::table('historical_sales')->delete();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('historical_sale_items')->insert([
                'historical_sale_id' => $headerId, 'source_system' => 'synthetic',
                'source_line_id' => 'orphan-one', 'name' => 'Synthetic orphan line',
                'quantity' => '1.0000', 'mapping_status' => 'unmatched',
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire historical archives while records exist.')
            ->and(Schema::hasTable('historical_sales'))->toBeTrue()
            ->and(Schema::hasTable('historical_sale_items'))->toBeTrue();
    });
});

test('retirement refuses same and cross schema external foreign keys', function (): void {
    [$tenant] = archiveRetirementTenant('foreign');
    [$other] = archiveRetirementTenant('foreign-other');
    Archives::restore($tenant);
    Archives::withConnection($tenant, function () use ($tenant, $other): void {
        $migration = Archives::migration();
        foreach (['historical_sales', 'historical_sale_items'] as $name) {
            Schema::create('synthetic_archive_dependents', function (Blueprint $table) use ($name): void {
                $table->id();
                $table->foreignId('archive_id')->constrained($name);
            });
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire historical archives with external foreign key dependencies.')
                ->and(Schema::hasTable('historical_sales'))->toBeTrue()
                ->and(Schema::hasTable('historical_sale_items'))->toBeTrue();
            Schema::drop('synthetic_archive_dependents');
        }

        $admin = DB::connection('tenant_provisioner');
        $otherDb = MySqlTenantIdentifier::quoteIdentifier(MySqlTenantIdentifier::databaseNameFor($other));
        $tenantDb = MySqlTenantIdentifier::quoteIdentifier(MySqlTenantIdentifier::databaseNameFor($tenant));
        $admin->statement("CREATE TABLE {$otherDb}.`synthetic_archive_dependents` (`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `archive_id` BIGINT UNSIGNED NOT NULL, CONSTRAINT `synthetic_archive_cross_fk` FOREIGN KEY (`archive_id`) REFERENCES {$tenantDb}.`historical_sales` (`id`)) ENGINE=InnoDB");
        try {
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire historical archives with external foreign key dependencies.')
                ->and(Schema::hasTable('historical_sales'))->toBeTrue()
                ->and(Schema::hasTable('historical_sale_items'))->toBeTrue();
        } finally {
            $admin->statement("DROP TABLE {$otherDb}.`synthetic_archive_dependents`");
        }
    });
});

test('retirement refuses dependent views and triggers', function (): void {
    [$tenant] = archiveRetirementTenant('objects');
    Archives::restore($tenant);
    Archives::withConnection($tenant, function (): void {
        $migration = Archives::migration();
        DB::statement('CREATE VIEW `synthetic_archive_view` AS SELECT `id` FROM `historical_sales`');
        try {
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire historical archives with dependent views or triggers.')
                ->and(Schema::hasTable('historical_sales'))->toBeTrue()
                ->and(Schema::hasTable('historical_sale_items'))->toBeTrue();
        } finally {
            DB::statement('DROP VIEW `synthetic_archive_view`');
        }

        DB::statement('CREATE TRIGGER `synthetic_archive_trigger` BEFORE INSERT ON `historical_sales` FOR EACH ROW SET NEW.`currency` = NEW.`currency`');
        try {
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire historical archives with dependent views or triggers.')
                ->and(Schema::hasTable('historical_sales'))->toBeTrue()
                ->and(Schema::hasTable('historical_sale_items'))->toBeTrue();
        } finally {
            DB::statement('DROP TRIGGER `synthetic_archive_trigger`');
        }
    });
});

test('partial archive pair refuses retirement and rollback refuses occupied names', function (): void {
    [$tenant] = archiveRetirementTenant('partial');
    Archives::restore($tenant);
    Archives::withConnection($tenant, function (): void {
        $migration = Archives::migration();
        Schema::drop('historical_sale_items');
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire a partial historical archive schema.')
            ->and(Schema::hasTable('historical_sales'))->toBeTrue();
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot restore historical archives over existing tables.');
        Schema::drop('historical_sales');
        $migration->down();
        Schema::disableForeignKeyConstraints();
        try {
            Schema::drop('historical_sales');
        } finally {
            Schema::enableForeignKeyConstraints();
        }
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire a partial historical archive schema.')
            ->and(Schema::hasTable('historical_sale_items'))->toBeTrue();
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot restore historical archives over existing tables.');
        Schema::drop('historical_sale_items');
        $migration->up();
        $migration->down();
        expect(Schema::hasTable('historical_sales'))->toBeTrue()
            ->and(Schema::hasTable('historical_sale_items'))->toBeTrue();
    });
});

test('rollback restores original archive columns indexes and foreign keys without mappings', function (): void {
    [$tenant] = archiveRetirementTenant('roundtrip');
    Archives::withConnection($tenant, function (): void {
        $original = require database_path('migrations/tenant/2026_10_07_142747_create_pos_history_archive_tables.php');
        $original->up();
        $expected = archivePairSchema();
        $original->down();
        expect(Schema::hasTable('legacy_product_mappings'))->toBeFalse();

        $migration = Archives::migration();
        $migration->down();
        expect(archivePairSchema())->toBe($expected)
            ->and(Schema::hasTable('legacy_product_mappings'))->toBeFalse();
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot restore historical archives over existing tables.');
        $migration->up();
        $migration->up();
        expect(Schema::hasTable('historical_sales'))->toBeFalse()
            ->and(Schema::hasTable('historical_sale_items'))->toBeFalse();
    });
});

test('central and mispointed tenant migration connections are rejected before archive table work', function (): void {
    [$tenant] = archiveRetirementTenant('context');
    $migration = Archives::migration();
    $centralUsers = DB::connection('central')->table('users')->count();
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Tenant archive retirement requires a verified tenant migration connection.')
        ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'Tenant archive retirement requires a verified tenant migration connection.');

    $name = 'tenant_migration';
    $original = config("database.connections.{$name}");
    $alias = config('database.connections.central');
    unset($alias['url']);
    $previousDefault = DB::getDefaultConnection();
    try {
        DB::purge($name);
        config()->set("database.connections.{$name}", $alias);
        DB::setDefaultConnection($name);
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Tenant archive retirement requires a verified tenant migration connection.')
            ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'Tenant archive retirement requires a verified tenant migration connection.');
    } finally {
        DB::setDefaultConnection($previousDefault);
        DB::purge($name);
        config()->set("database.connections.{$name}", $original);
    }
    expect(DB::connection('central')->table('users')->count())->toBe($centralUsers);

    Archives::withConnection($tenant, function (): void {
        $marker = (array) DB::table('tenant_database_metadata')->where('singleton_id', 1)->first();
        try {
            foreach ([['tenant_id' => 'wrong-tenant'], ['database_name' => 'wrong-database']] as $invalid) {
                DB::table('tenant_database_metadata')->where('singleton_id', 1)->update($invalid);
                expect(fn () => Archives::migration()->up())->toThrow(RuntimeException::class, 'Tenant archive retirement requires a verified tenant migration connection.')
                    ->and(fn () => Archives::migration()->down())->toThrow(RuntimeException::class, 'Tenant archive retirement requires a verified tenant migration connection.')
                    ->and(Schema::hasTable('historical_sales'))->toBeFalse();
                DB::table('tenant_database_metadata')->where('singleton_id', 1)->update([
                    'tenant_id' => $marker['tenant_id'], 'database_name' => $marker['database_name'],
                ]);
            }
        } finally {
            DB::table('tenant_database_metadata')->where('singleton_id', 1)->update([
                'tenant_id' => $marker['tenant_id'], 'database_name' => $marker['database_name'],
            ]);
        }
    });
});

function archiveRetirementTenant(string $purpose): array
{
    $suffix = Str::lower(Str::random(8));

    return provisionTestTenant("archive_retirement_{$purpose}_{$suffix}", "archive-retirement-{$purpose}-{$suffix}.test");
}

function archivePairSchema(): array
{
    $schema = Schema::connection('tenant_migration');
    $connection = DB::connection('tenant_migration');
    $result = [];
    foreach (['historical_sales', 'historical_sale_items'] as $name) {
        $result[$name] = [
            'columns' => $schema->getColumns($name),
            'indexes' => $schema->getIndexes($name),
            'foreign_keys' => array_map(
                static fn (object $key): array => (array) $key,
                $connection->select(<<<'SQL'
                    SELECT r.TABLE_NAME, r.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE
                    FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS r
                    JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k USING (CONSTRAINT_SCHEMA, CONSTRAINT_NAME, TABLE_NAME)
                    WHERE r.CONSTRAINT_SCHEMA = DATABASE() AND r.TABLE_NAME = ?
                    ORDER BY r.CONSTRAINT_NAME, k.ORDINAL_POSITION
                    SQL, [$name]),
            ),
        ];
    }

    return $result;
}

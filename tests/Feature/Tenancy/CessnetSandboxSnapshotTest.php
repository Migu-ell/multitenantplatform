<?php

use App\Actions\Sandbox\ImportCessnetSandboxSnapshot;
use App\Models\Category;
use App\Models\HistoricalImportBatch;
use App\Models\HistoricalImportRecord;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\ArchiveRetirementFixture;

test('synthetic CESSNET snapshot retains native history and source catalog stock', function (): void {
    [$tenant, $admin] = provisionTestTenant('sandbox-snapshot-a', 'sandbox-snapshot-a.test');
    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('historical_sales'))->toBeFalse()
        ->and(Schema::connection('tenant')->hasTable('historical_sale_items'))->toBeFalse();
    $action = app(ImportCessnetSandboxSnapshot::class);
    $snapshot = sandboxSnapshot();
    $result = $action->execute($snapshot, $admin, (string) $tenant->id);

    expect($result['products'])->toBe(3)
        ->and($result['sales'])->toBe(2)
        ->and($result['lines'])->toBe(3)
        ->and($result['replay'])->toBeFalse()
        ->and(Product::query()->count())->toBe(3)
        ->and(Sale::query()->count())->toBe(2)
        ->and(SaleItem::query()->count())->toBe(3)
        ->and(HistoricalImportRecord::query()->count())->toBe(2)
        ->and(User::query()->count())->toBe(1);

    $printer = Product::query()->where('sku', 'CAT-001')->sole();
    $service = Product::query()->where('sku', 'CAT-002')->sole();
    expect($printer->stock)->toBe(17)
        ->and($printer->low_stock_threshold)->toBe(3)
        ->and($service->stock)->toBe(0)
        ->and($printer->uom)->toBeNull()
        ->and(Category::query()->count())->toBe(1);

    $first = Sale::query()->orderBy('id')->firstOrFail();
    expect($first->occurred_at->format('Y-m-d H:i:s'))->toBe('2026-10-04 15:30:00')
        ->and($first->subtotal)->toBe('100.00')
        ->and($first->discount_amount)->toBe('-2.00')
        ->and($first->labor_amount)->toBe('15.00')
        ->and($first->total_amount)->toBe('117.00')
        ->and($first->amount_paid)->toBe('120.00')
        ->and($first->change_amount)->toBe('3.00')
        ->and($first->created_at->isToday())->toBeTrue();
    $linked = $first->items()->orderBy('id')->firstOrFail();
    $orphan = $first->items()->orderByDesc('id')->firstOrFail();
    expect($linked->product_id)->toBe($printer->id)
        ->and($linked->quantity)->toBe(2)
        ->and($linked->unit_price)->toBe('25.00')
        ->and($linked->line_total)->toBe('60.00')
        ->and($linked->warranty_days)->toBeNull()
        ->and($orphan->product_id)->toBeNull()
        ->and($orphan->name)->toBe('Deleted legacy item');

    $provenance = HistoricalImportRecord::query()->where('source_id', 'S-101')->sole()->metadata;
    expect($provenance['source_quotation_id'])->toBe('Q-42')
        ->and($provenance['source_header']['discount'])->toBe('-2.00')
        ->and($provenance['source_lines'][1]['source_product_id'])->toBe('9999')
        ->and(HistoricalImportBatch::query()->sole()->preview['stock_basis'])->toBe('source_catalog_snapshot');

    $replay = $action->execute($snapshot, $admin, (string) $tenant->id);
    expect($replay['replay'])->toBeTrue()
        ->and($replay['batch_id'])->toBe($result['batch_id'])
        ->and(Sale::query()->count())->toBe(2)
        ->and(Product::query()->where('sku', 'CAT-001')->sole()->stock)->toBe(17);
});

test('sandbox snapshot rejects a wrong tenant and nonempty target', function (): void {
    [$tenant, $admin] = provisionTestTenant('sandbox-snapshot-b', 'sandbox-snapshot-b.test');
    initializeTestTenant($tenant);
    $action = app(ImportCessnetSandboxSnapshot::class);
    expect(fn () => $action->execute(sandboxSnapshot(), $admin, 'another-tenant'))
        ->toThrow(RuntimeException::class);
    expect(Product::query()->count())->toBe(0);

    Product::query()->create(['sku' => 'EXISTING', 'name' => 'Existing', 'price' => '1.00', 'stock' => 4]);
    expect(fn () => $action->execute(sandboxSnapshot(), $admin, (string) $tenant->id))
        ->toThrow(RuntimeException::class);
    expect(Product::query()->count())->toBe(1)
        ->and(Sale::query()->count())->toBe(0)
        ->and(HistoricalImportBatch::query()->count())->toBe(0);
});

test('sandbox snapshot permits an empty old archive pair and refuses retained archive rows', function (): void {
    [$emptyTenant, $emptyAdmin] = provisionTestTenant('sandbox-archive-empty', 'sandbox-archive-empty.test');
    ArchiveRetirementFixture::withConnection($emptyTenant, fn () => ArchiveRetirementFixture::migration()->down());
    initializeTestTenant($emptyTenant);
    expect(app(ImportCessnetSandboxSnapshot::class)->execute(sandboxSnapshot(), $emptyAdmin, (string) $emptyTenant->id)['replay'])
        ->toBeFalse();
    tenancy()->end();

    [$retainedTenant, $retainedAdmin] = provisionTestTenant('sandbox-archive-retained', 'sandbox-archive-retained.test');
    ArchiveRetirementFixture::withConnection($retainedTenant, fn () => ArchiveRetirementFixture::migration()->down());
    initializeTestTenant($retainedTenant);
    $db = DB::connection('tenant');
    $batch = (string) Str::uuid();
    $db->table('historical_import_batches')->insert([
        'id' => $batch, 'actor_id' => $retainedAdmin->id, 'kind' => 'sales', 'format' => 'synthetic',
        'source_system' => 'synthetic_archive', 'timezone' => 'Asia/Manila',
        'source_sha256' => hash('sha256', 'synthetic-archive'),
    ]);
    $db->table('historical_sales')->insert([
        'batch_id' => $batch, 'source_system' => 'synthetic_archive', 'source_sale_id' => 'synthetic-1',
        'payload_sha256' => hash('sha256', 'synthetic-row'), 'sold_at' => '2026-10-01 00:00:00',
        'source_timestamp' => '2026-10-01T08:00:00+08:00', 'currency' => 'PHP',
    ]);
    expect(fn () => app(ImportCessnetSandboxSnapshot::class)->execute(sandboxSnapshot(), $retainedAdmin, (string) $retainedTenant->id))
        ->toThrow(RuntimeException::class, 'The sandbox target already contains business data.');
    expect($db->table('historical_sales')->count())->toBe(1)
        ->and(Product::query()->count())->toBe(0);
});

test('sandbox snapshot refuses rows in an old optional target table', function (string $table): void {
    $tenantId = 'sandbox-retired-'.($table === 'repair_items' ? 'repair' : 'mapping');
    [$tenant, $admin] = provisionTestTenant($tenantId, $tenantId.'.test');
    initializeTestTenant($tenant);
    $migrationConnection = 'tenant_migration';
    $original = config("database.connections.{$migrationConnection}");
    $connection = $original;
    unset($connection['url']);
    $connection['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);
    try {
        DB::purge($migrationConnection);
        config()->set("database.connections.{$migrationConnection}", $connection);
        Schema::connection($migrationConnection)->create($table, function ($blueprint): void {
            $blueprint->id();
        });
    } finally {
        DB::purge($migrationConnection);
        config()->set("database.connections.{$migrationConnection}", $original);
    }
    DB::connection('tenant')->table($table)->insert(['id' => 1]);

    expect(fn () => app(ImportCessnetSandboxSnapshot::class)->execute(sandboxSnapshot(), $admin, (string) $tenant->id))
        ->toThrow(RuntimeException::class, 'The sandbox target already contains business data.');
    expect(Product::query()->count())->toBe(0)
        ->and(Sale::query()->count())->toBe(0)
        ->and(HistoricalImportBatch::query()->count())->toBe(0)
        ->and(DB::connection('tenant')->table($table)->count())->toBe(1);

    DB::connection('tenant')->table($table)->delete();
    expect(app(ImportCessnetSandboxSnapshot::class)->execute(sandboxSnapshot(), $admin, (string) $tenant->id)['replay'])
        ->toBeFalse();
})->with(['repair_items', 'legacy_product_mappings']);

test('a database failure during the last receipt rolls back catalog and every receipt', function (): void {
    [$tenant, $admin] = provisionTestTenant('sandbox-snapshot-c', 'sandbox-snapshot-c.test');
    initializeTestTenant($tenant);
    $snapshot = sandboxSnapshot();
    $snapshot['sales'][1]['lines'][0]['name'] = str_repeat('X', 256);

    expect(fn () => app(ImportCessnetSandboxSnapshot::class)->execute($snapshot, $admin, (string) $tenant->id))
        ->toThrow(RuntimeException::class);
    expect(Product::query()->count())->toBe(0)
        ->and(Category::query()->count())->toBe(0)
        ->and(Sale::query()->count())->toBe(0)
        ->and(SaleItem::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)
        ->and(HistoricalImportBatch::query()->count())->toBe(0);
});

test('stale administrator and duplicate source identifiers fail closed', function (): void {
    [$tenant, $admin] = provisionTestTenant('sandbox-snapshot-d', 'sandbox-snapshot-d.test');
    initializeTestTenant($tenant);
    $snapshot = sandboxSnapshot();
    $snapshot['products'][2]['source_id'] = '101';
    expect(fn () => app(ImportCessnetSandboxSnapshot::class)->execute($snapshot, $admin, (string) $tenant->id))
        ->toThrow(RuntimeException::class);

    $admin->update(['is_active' => false]);
    expect(fn () => app(ImportCessnetSandboxSnapshot::class)->execute(sandboxSnapshot(), $admin, (string) $tenant->id))
        ->toThrow(RuntimeException::class);
    expect(HistoricalImportBatch::query()->count())->toBe(0);
});

function sandboxSnapshot(): array
{
    return [
        'source_sha256' => str_repeat('a', 64),
        'source_cutoff' => '2026-10-05',
        'products' => [
            ['source_id' => '101', 'sku' => 'CAT-001', 'name' => 'Printer', 'category' => 'Equipment', 'price' => '25.00', 'cost' => '0.00', 'stock' => '17', 'low_stock_threshold' => '3', 'uom' => null],
            ['source_id' => '102', 'sku' => 'CAT-002', 'name' => 'Printing', 'category' => 'Equipment', 'price' => '40.00', 'cost' => '0.00', 'stock' => '0', 'uom' => null],
            ['source_id' => '103', 'sku' => 'CAT-003', 'name' => 'Paper', 'category' => null, 'price' => '5.00', 'cost' => '0.00', 'stock' => '12', 'uom' => null],
        ],
        'sales' => [
            [
                'source_id' => 'S-101', 'sold_at' => '2026-10-04 23:30:00',
                'source_created_at' => '2026-10-04 23:30:00', 'source_quotation_id' => 'Q-42',
                'subtotal' => '100.00', 'discount' => '-2.00', 'labor' => '15.00',
                'tax' => '0.00', 'total' => '117.00', 'paid' => '120.00', 'change' => '3.00',
                'payment_method' => 'cash',
                'lines' => [
                    ['source_id' => 'L-1', 'source_product_id' => '101', 'name' => 'Printer', 'uom' => null, 'quantity' => '2.0', 'unit_price' => '25.00', 'line_total' => '60.00'],
                    ['source_id' => 'L-2', 'source_product_id' => '9999', 'name' => 'Deleted legacy item', 'uom' => null, 'quantity' => '1', 'unit_price' => '40.00', 'line_total' => '40.00'],
                ],
            ],
            [
                'source_id' => 'S-102', 'sold_at' => '2026-10-05 08:00:00',
                'source_created_at' => '2026-10-05 08:00:00', 'source_quotation_id' => null,
                'subtotal' => '5.00', 'discount' => '0.00', 'labor' => '0.00',
                'tax' => '0.00', 'total' => '5.00', 'paid' => '5.00', 'change' => '0.00',
                'payment_method' => 'cash',
                'lines' => [
                    ['source_id' => 'L-3', 'source_product_id' => null, 'name' => 'Old loose line', 'uom' => null, 'quantity' => '1', 'unit_price' => '5.00', 'line_total' => '5.00'],
                ],
            ],
        ],
    ];
}

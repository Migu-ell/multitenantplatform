<?php

use App\Enums\InventoryImportBatchStatus;
use App\Jobs\CommitInventoryImport;
use App\Models\InventoryImportBatch;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

test('inventory import routes require authentication and a shop administrator', function (): void {
    [$tenant, $admin] = provisionTestTenant(importWizardTenantId('access'), importWizardDomain('access'));
    initializeTestTenant($tenant);
    $cashier = User::query()->create([
        'name' => 'Test Cashier',
        'email' => 'cashier@access.test',
        'password' => 'password',
        'role' => 'cashier',
        'is_active' => true,
    ]);
    tenancy()->end();

    $this->get(importWizardUrl($tenant, '/import'))->assertRedirect('/login');

    $this->actingAs($cashier, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get(importWizardUrl($tenant, '/import'))
        ->assertForbidden();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get(importWizardUrl($tenant, '/import'))
        ->assertOk()
        ->assertSeeText('Import products')
        ->assertSeeText('Download product template')
        ->assertSeeText('SKU, product name, and selling price are required');
});

test('inventory import source routes retain their read and write throttles', function (): void {
    foreach ([
        'app.products.import.mapping',
        'app.products.import.show',
        'app.products.import.status',
        'app.products.import.report',
    ] as $name) {
        expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())
            ->toContain('throttle:import-reads');
    }

    foreach (['app.products.import.prepare', 'app.products.import.confirm'] as $name) {
        expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())
            ->toContain('throttle:imports');
    }
});

test('csv upload creates a private ready preview without product writes', function (): void {
    [$tenant, $admin] = provisionTestTenant(importWizardTenantId('preview'), importWizardDomain('preview'));
    tenancy()->end();

    $upload = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post(importWizardUrl($tenant, '/import'), [
            'upload_token' => (string) Str::uuid(),
            'inventory_file' => UploadedFile::fake()->createWithContent(
                'shop-items.csv',
                importWizardCsv(),
            ),
        ]);

    initializeTestTenant($tenant);
    $batch = InventoryImportBatch::query()->sole();
    expect($batch->status)->toBe(InventoryImportBatchStatus::Ready)
        ->and(Product::query()->count())->toBe(0)
        ->and($batch->source_path)->toStartWith('inventory-imports/')
        ->and($batch->source_path)->not->toContain('shop-items');
    tenancy()->end();

    $upload->assertRedirect(importWizardUrl($tenant, "/import/{$batch->id}"));

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get(importWizardUrl($tenant, "/import/{$batch->id}/mapping"))
        ->assertRedirect(importWizardUrl($tenant, "/import/{$batch->id}"));

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get(importWizardUrl($tenant, "/import/{$batch->id}"))
        ->assertOk();

    initializeTestTenant($tenant);
    $prepared = $batch->fresh();
    expect($prepared->status)->toBe(InventoryImportBatchStatus::Ready)
        ->and($prepared->valid_rows)->toBe(2)
        ->and(Product::query()->count())->toBe(0);
    $stagedHash = $prepared->staged_sha256;
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post(importWizardUrl($tenant, "/import/{$batch->id}/prepare"), [
            'batch_version' => 0,
            'mapping' => importWizardMapping(),
        ])
        ->assertNotFound();

    initializeTestTenant($tenant);
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Ready)
        ->and($batch->fresh()->staged_sha256)->toBe($stagedHash)
        ->and(Product::query()->count())->toBe(0);
});

test('a one row csv template with only required columns reaches review', function (): void {
    [$tenant, $admin] = provisionTestTenant(importWizardTenantId('minimal'), importWizardDomain('minimal'));
    tenancy()->end();

    $response = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post(importWizardUrl($tenant, '/import'), [
            'upload_token' => (string) Str::uuid(),
            'inventory_file' => UploadedFile::fake()->createWithContent('products.csv', "sku,name,price\nA,Test,10.00\n"),
        ]);

    initializeTestTenant($tenant);
    $batch = InventoryImportBatch::query()->sole();
    expect($batch->status)->toBe(InventoryImportBatchStatus::Ready)
        ->and($batch->valid_rows)->toBe(1)
        ->and(Product::query()->count())->toBe(0);
    tenancy()->end();
    $response->assertRedirect(importWizardUrl($tenant, "/import/{$batch->id}"));
});

test('template validation rejects unsupported headings before storing a batch', function (string $csv): void {
    [$tenant, $admin] = provisionTestTenant(importWizardTenantId('mapping'), importWizardDomain('mapping'));
    tenancy()->end();
    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post(importWizardUrl($tenant, '/import'), [
            'upload_token' => (string) Str::uuid(),
            'inventory_file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ])->assertRedirect()->assertSessionHas('error');

    initializeTestTenant($tenant);
    expect(InventoryImportBatch::query()->count())->toBe(0)
        ->and(Product::query()->count())->toBe(0);
})->with([
    'renamed heading' => ["Item Code,name,price\nA,Test,10.00\n"],
    'duplicate heading' => ["sku,name,price,sku\nA,Test,10.00,A\n"],
    'cost heading' => ["sku,name,price,cost\nA,Test,10.00,3.00\n"],
    'alternate unit heading' => ["sku,name,price,alt_uom\nA,Test,10.00,box\n"],
    'alternate factor heading' => ["sku,name,price,alt_factor\nA,Test,10.00,12\n"],
    'alternate price heading' => ["sku,name,price,alt_price\nA,Test,10.00,110.00\n"],
    'missing required heading' => ["sku,name\nA,Test\n"],
    'unknown heading' => ["sku,name,price,note\nA,Test,10.00,Example\n"],
    'blank heading' => ["sku,name,price,\nA,Test,10.00,\n"],
]);

test('confirmation supports explicit duplicate behavior and replay without changing existing stock', function (): void {
    [$tenant, $admin] = provisionTestTenant(importWizardTenantId('confirm'), importWizardDomain('confirm'));
    initializeTestTenant($tenant);
    Product::query()->create([
        'sku' => 'ITEM-001',
        'name' => 'Existing item',
        'price' => '25.00',
        'cost' => '10.00',
        'stock' => 44,
        'low_stock_threshold' => 3,
        'alt_uom' => 'box',
        'alt_factor' => '12.00',
        'alt_price' => '270.00',
        'is_active' => true,
    ]);
    tenancy()->end();
    $batch = importWizardPreparedCsv($tenant, $admin);
    $confirmationToken = (string) Str::uuid();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get(importWizardUrl($tenant, "/import/{$batch->id}"))
        ->assertOk()
        ->assertSeeText('Existing SKUs')
        ->assertSeeText('Updating an existing product never changes its stock.');

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post(importWizardUrl($tenant, "/import/{$batch->id}/confirm"), [
            'batch_version' => $batch->version,
            'confirmation_token' => $confirmationToken,
            'duplicate_strategy' => 'update',
            'confirm_import' => '1',
        ])
        ->assertRedirect(importWizardUrl($tenant, "/import/{$batch->id}"));

    initializeTestTenant($tenant);
    $batch->refresh();
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Completed)
        ->and(Product::query()->where('sku', 'ITEM-001')->sole()->stock)->toBe(44)
        ->and(Product::query()->where('sku', 'ITEM-001')->sole()->cost)->toBe('10.00')
        ->and(Product::query()->where('sku', 'ITEM-001')->sole()->alt_uom)->toBe('box')
        ->and(Product::query()->where('sku', 'ITEM-001')->sole()->alt_factor)->toBe('12.00')
        ->and(Product::query()->where('sku', 'ITEM-001')->sole()->alt_price)->toBe('270.00')
        ->and(Product::query()->where('sku', 'ITEM-001')->sole()->name)->toBe('Widget alpha')
        ->and(Product::query()->count())->toBe(2);
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post(importWizardUrl($tenant, "/import/{$batch->id}/confirm"), [
            'batch_version' => $batch->version,
            'confirmation_token' => $confirmationToken,
            'duplicate_strategy' => 'update',
            'confirm_import' => '1',
        ])
        ->assertRedirect(importWizardUrl($tenant, "/import/{$batch->id}"));

    initializeTestTenant($tenant);
    expect(Product::query()->count())->toBe(2);
});

test('large confirmations queue an encrypted batch and expose only safe status fields', function (): void {
    [$tenant, $admin] = provisionTestTenant(importWizardTenantId('queue'), importWizardDomain('queue'));
    $batch = importWizardPreparedCsv($tenant, $admin);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);
    $confirmationToken = (string) Str::uuid();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post(importWizardUrl($tenant, "/import/{$batch->id}/confirm"), [
            'batch_version' => $batch->version,
            'confirmation_token' => $confirmationToken,
            'duplicate_strategy' => 'fail',
            'confirm_import' => '1',
        ])
        ->assertRedirect(importWizardUrl($tenant, "/import/{$batch->id}"))
        ->assertSessionHas('success');

    Queue::assertPushed(CommitInventoryImport::class, 1);
    initializeTestTenant($tenant);
    expect($batch->fresh()->queued_at)->not->toBeNull()
        ->and(Product::query()->count())->toBe(0);
    tenancy()->end();

    $response = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->getJson(importWizardUrl($tenant, "/import/{$batch->id}/status"))
        ->assertOk()
        ->assertJsonPath('data.queued', true)
        ->assertJsonMissingPath('data.source_path')
        ->assertJsonMissingPath('data.source_sha256')
        ->assertJsonMissingPath('data.original_filename')
        ->assertJsonMissingPath('data.mapping');

    expect($response->getContent())->not->toContain('Widget alpha');
});

test('a tenant cannot download another tenant import report or access its private file', function (): void {
    [$tenantA, $adminA] = provisionTestTenant(importWizardTenantId('tenant-a'), importWizardDomain('tenant-a'));
    [$tenantB, $adminB] = provisionTestTenant(importWizardTenantId('tenant-b'), importWizardDomain('tenant-b'));
    $batch = importWizardPreparedCsv($tenantB, $adminB);

    $this->actingAs($adminB, 'web')
        ->withSession(['tenant_context_id' => $tenantB->id])
        ->post(importWizardUrl($tenantB, "/import/{$batch->id}/confirm"), [
            'batch_version' => $batch->version,
            'confirmation_token' => (string) Str::uuid(),
            'duplicate_strategy' => 'fail',
            'confirm_import' => '1',
        ])
        ->assertRedirect(importWizardUrl($tenantB, "/import/{$batch->id}"));

    initializeTestTenant($tenantB);
    $batch->refresh();
    $reportPath = (string) $batch->report_path;
    expect($batch->status)->toBe(InventoryImportBatchStatus::Completed)
        ->and($reportPath)->toBe("inventory-imports/{$batch->id}/result.json")
        ->and(Storage::disk('local')->exists($reportPath))->toBeTrue();
    tenancy()->end();

    $ownReport = $this->actingAs($adminB, 'web')
        ->withSession(['tenant_context_id' => $tenantB->id])
        ->get(importWizardUrl($tenantB, "/import/{$batch->id}/report"))
        ->assertOk()
        ->assertDownload('inventory-import-completed.csv')
        ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    $csv = $ownReport->streamedContent();
    $metrics = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''),
        preg_split('/\r?\n/', trim($csv)));
    expect($metrics)->toContain(['Created products', '2']);
    expect($csv)->not->toContain('Widget alpha');

    foreach ([
        "/import/{$batch->id}",
        "/import/{$batch->id}/status",
        "/import/{$batch->id}/report",
    ] as $path) {
        $this->actingAs($adminA, 'web')
            ->withSession(['tenant_context_id' => $tenantA->id])
            ->get(importWizardUrl($tenantA, $path))
            ->assertNotFound();
    }

    initializeTestTenant($tenantA);
    expect(Storage::disk('local')->exists($reportPath))->toBeFalse();
});

test('invalid upload content is rejected and the template is downloadable', function (): void {
    [$tenant, $admin] = provisionTestTenant(importWizardTenantId('file'), importWizardDomain('file'));
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post(importWizardUrl($tenant, '/import'), [
            'upload_token' => (string) Str::uuid(),
            'inventory_file' => UploadedFile::fake()->create('inventory.csv', 10, 'image/png'),
        ])
        ->assertSessionHasErrors('inventory_file');

    $template = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get(importWizardUrl($tenant, '/import/template'))
        ->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8')
        ->assertDownload('magjp-inventory-template.csv');
    $headers = str_getcsv(strtok($template->streamedContent(), "\n"));
    expect($headers)->toBe([
        'sku', 'name', 'price', 'category', 'opening_stock',
        'low_stock_threshold', 'uom',
    ]);
});

test('xlsx upload uses its first worksheet and reaches review without product writes', function (): void {
    [$tenant, $admin] = provisionTestTenant(importWizardTenantId('xlsx'), importWizardDomain('xlsx'));
    $spreadsheet = new Spreadsheet;
    $first = $spreadsheet->getActiveSheet();
    $first->setTitle('Products');
    $first->fromArray([['sku', 'name', 'price', 'opening_stock'], ['XLS-1', 'Workbook item', '25.00', '7']]);
    $spreadsheet->createSheet()->fromArray([['unrelated'], ['ignored']]);
    $path = tempnam(sys_get_temp_dir(), 'import-xlsx-');
    (new Xlsx($spreadsheet))->save($path);
    $contents = file_get_contents($path);
    unlink($path);
    $spreadsheet->disconnectWorksheets();
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post(importWizardUrl($tenant, '/import'), [
            'upload_token' => (string) Str::uuid(),
            'inventory_file' => UploadedFile::fake()->createWithContent('products.xlsx', $contents),
        ])->assertRedirect();

    initializeTestTenant($tenant);
    $batch = InventoryImportBatch::query()->sole();
    expect($batch->status)->toBe(InventoryImportBatchStatus::Ready)
        ->and($batch->sheet_name)->toBe('Products')
        ->and($batch->valid_rows)->toBe(1)
        ->and(Product::query()->count())->toBe(0);
});

test('historical import HTTP routes are unavailable by default', function (): void {
    [$tenant, $admin] = provisionTestTenant(importWizardTenantId('history-off'), importWizardDomain('history-off'));
    tenancy()->end();
    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get(importWizardUrl($tenant, '/history-imports'))
        ->assertNotFound();
});

test('customer upload rejects legacy SQL exports', function (): void {
    [$tenant, $admin] = provisionTestTenant(importWizardTenantId('cessnet'), importWizardDomain('cessnet'));
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post(importWizardUrl($tenant, '/import'), [
            'upload_token' => (string) Str::uuid(),
            'inventory_file' => UploadedFile::fake()->createWithContent('cessnet.sql', importWizardCessnetFixture()),
        ])
        ->assertSessionHasErrors('inventory_file');

    initializeTestTenant($tenant);
    expect(InventoryImportBatch::query()->count())->toBe(0)
        ->and(Product::query()->count())->toBe(0);
});

function importWizardUploadedCsv($tenant, User $admin): InventoryImportBatch
{
    tenancy()->end();
    test()->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post(importWizardUrl($tenant, '/import'), [
            'upload_token' => (string) Str::uuid(),
            'inventory_file' => UploadedFile::fake()->createWithContent('inventory.csv', importWizardCsv()),
        ])
        ->assertRedirect();

    initializeTestTenant($tenant);
    $batch = InventoryImportBatch::query()->sole();
    tenancy()->end();

    return $batch;
}

function importWizardPreparedCsv($tenant, User $admin): InventoryImportBatch
{
    $batch = importWizardUploadedCsv($tenant, $admin);
    initializeTestTenant($tenant);
    $batch->refresh();
    tenancy()->end();

    return $batch;
}

function importWizardCsv(): string
{
    return <<<'CSV'
sku,name,price,category,opening_stock
ITEM-001,Widget alpha,49.50,General,5
ITEM-002,Widget beta,79.00,General,3
CSV;
}

function importWizardCessnetFixture(): string
{
    return <<<'SQL'
BEGIN TRANSACTION;
CREATE TABLE IF NOT EXISTS "categories" (
    "id" INTEGER,
    "name" TEXT NOT NULL UNIQUE,
    PRIMARY KEY("id" AUTOINCREMENT)
);
CREATE TABLE IF NOT EXISTS "products" (
    "id" INTEGER,
    "sku" TEXT UNIQUE,
    "name" TEXT,
    "price" REAL,
    "stock" INTEGER,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "category" TEXT,
    "uom" TEXT,
    "alt_uom" TEXT DEFAULT NULL,
    "alt_factor" REAL DEFAULT 1,
    "alt_price" REAL DEFAULT NULL,
    "cost" REAL DEFAULT 0,
    "critical_stock" REAL DEFAULT 10,
    PRIMARY KEY("id" AUTOINCREMENT)
);
INSERT INTO "categories" VALUES (1,'General');
INSERT INTO "products" VALUES (1,'LEGACY-1','Legacy item',99.00,4,'2026-08-01 08:00:00','General','piece',NULL,1.0,NULL,70.00,2.0);
INSERT INTO "users" VALUES (99,'Ignored user');
INSERT INTO "sales" VALUES (99,999.00);
COMMIT;
SQL;
}

/** @return array<string, string> */
function importWizardMapping(): array
{
    return [
        'sku' => 'sku',
        'name' => 'name',
        'price' => 'price',
        'category' => 'category',
        'opening_stock' => 'opening_stock',
    ];
}

function importWizardTenantId(string $suffix): string
{
    return 'iw_'.Str::slug($suffix, '_').'_'.Str::lower(Str::random(5));
}

function importWizardDomain(string $suffix): string
{
    return 'iw-'.Str::slug($suffix).'-'.Str::lower(Str::random(5)).'.test';
}

function importWizardUrl($tenant, string $path): string
{
    return 'http://'.$tenant->domains->first()->domain.$path;
}

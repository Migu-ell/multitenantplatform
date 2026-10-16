<?php

use App\Actions\Imports\ImportProductsAction;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Support\Str;

test('legacy v1 imports exact product inventory fields and ignores unrelated tables', function (): void {
    [$tenant, $admin] = provisionTestTenant(importTenantId(), importDomain());
    initializeTestTenant($tenant);

    $counts = app(ImportProductsAction::class)->execute(legacyImportFixture(), $admin);
    $product = Product::query()->with('category')->sole();
    $stockLog = StockLog::query()->sole();

    expect($counts)->toBe(['categories' => 1, 'products' => 1])
        ->and(Category::query()->pluck('name')->all())->toBe(['Office Supplies'])
        ->and($product->sku)->toBe('PEN-01')
        ->and($product->name)->toBe("O'Reilly Pen")
        ->and($product->price)->toBe('19.99')
        ->and($product->stock)->toBe(37)
        ->and($product->cost)->toBe('12.34')
        ->and($product->low_stock_threshold)->toBe(7)
        ->and($product->uom)->toBe('piece')
        ->and($product->alt_uom)->toBe('box')
        ->and($product->alt_factor)->toBe('10.00')
        ->and($product->alt_price)->toBe('179.50')
        ->and($product->category->name)->toBe('Office Supplies')
        ->and($stockLog->old_stock)->toBe(0)
        ->and($stockLog->new_stock)->toBe(37)
        ->and($stockLog->qty_changed)->toBe(37)
        ->and(User::query()->count())->toBe(1)
        ->and(Customer::query()->count())->toBe(0)
        ->and(Sale::query()->count())->toBe(0);
});

test('import screen describes the fixed product template and review step', function (): void {
    [$tenant, $admin] = provisionTestTenant(importTenantId(), importDomain());
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get('http://'.$tenant->domains->first()->domain.'/import')
        ->assertOk()
        ->assertSeeText('Download product template')
        ->assertSeeText('Product template columns')
        ->assertSeeText('Upload and review')
        ->assertSeeText('Opening stock applies only to new products.')
        ->assertDontSeeText('SQL export')
        ->assertDontSeeText('Source column mapping');
});

function legacyImportFixture(): string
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
INSERT INTO "categories" VALUES (8,'Office Supplies');
INSERT INTO "products" VALUES (42,'PEN-01','O''Reilly Pen',19.99,37,'2026-07-13 10:00:00','Office Supplies','piece','box',10.0,179.50,12.34,7.0);
INSERT INTO "users" VALUES (999,'Imported Admin','imported@example.test','password');
INSERT INTO "customers" VALUES (999,'Ignored Customer');
INSERT INTO "sales" VALUES (999,999.99);
COMMIT;
SQL;
}

function importTenantId(): string
{
    return 'import_'.Str::lower(Str::random(8));
}

function importDomain(): string
{
    return 'import-'.Str::lower(Str::random(8)).'.test';
}

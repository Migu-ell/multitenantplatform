<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Str;

function inventoryExportFixture(): array
{
    $id = 'export_'.Str::lower(Str::random(10));
    [$tenant, $admin] = provisionTestTenant($id, str_replace('_', '-', $id).'.test');
    initializeTestTenant($tenant);

    return [$tenant, $admin, 'http://'.$tenant->domains->first()->domain];
}

function inventoryCsvRows(string $content): array
{
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $content));
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
        $rows[] = $row;
    }
    fclose($stream);

    return $rows;
}

test('inventory export matches filtered list across pages including archive and service scope', function (): void {
    [$tenant, $admin, $base] = inventoryExportFixture();
    $category = Category::query()->create(['name' => 'Review category']);
    for ($i = 0; $i < 14; $i++) {
        Product::query()->create([
            'sku' => sprintf('%05d', $i), 'name' => 'Stock '.$i, 'category_id' => $category->id,
            'price' => '10.25', 'cost' => '7.00', 'stock' => 42, 'low_stock_threshold' => 5,
            'uom' => 'piece', 'is_active' => $i !== 1, 'tracks_stock' => $i !== 2,
        ]);
    }
    Product::query()->create(['sku' => 'other', 'name' => 'Excluded', 'price' => '9.00', 'cost' => 0, 'stock' => 9, 'is_active' => true]);
    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);

    $list = $this->get($base.'/products?q=Review&sort=sku&direction=asc')->assertOk();
    expect($list->viewData('products')->total())->toBe(14)
        ->and($list->viewData('products')->count())->toBe(10);
    $response = $this->get($base.'/products/export?q=Review&sort=sku&direction=asc&page=2&per_page=10')->assertOk();
    $rows = inventoryCsvRows($response->streamedContent());
    expect($rows)->toHaveCount(15)
        ->and($rows[0])->not->toContain('Cost')
        ->and($rows[1][0])->toBe("'00000")
        ->and($rows[2][8])->toBe('Archived')
        ->and($rows[3][4])->toBe('')
        ->and($rows[3][5])->toBe('No')
        ->and($rows[1][9])->toMatch('/\+08:00$/');
    initializeTestTenant($tenant);
    expect(Product::query()->count())->toBe(15)->and(Product::query()->sum('stock'))->toBe('597');
});

test('inventory CSV quotes Unicode and formula-like cells without changing stored values', function (): void {
    [$tenant, $admin, $base] = inventoryExportFixture();
    $name = "=HYPERLINK(\"example\")\nJosé, paper";
    $product = Product::query()->create(['sku' => '00120', 'name' => $name, 'price' => '10.00', 'cost' => 0, 'stock' => 1, 'is_active' => true]);
    tenancy()->end();
    $response = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($base.'/products/export')->assertOk();
    $rows = inventoryCsvRows($response->streamedContent());
    expect($rows[1][0])->toBe("'00120")->and($rows[1][1])->toBe("'".$name);
    initializeTestTenant($tenant);
    expect($product->fresh()->name)->toBe($name)->and($product->fresh()->sku)->toBe('00120');
});

test('cashiers and technicians cannot export inventory even by direct URL', function (string $role): void {
    [$tenant, $admin, $base] = inventoryExportFixture();
    $user = User::query()->create(['name' => $role, 'email' => $role.'@export.test', 'password' => 'password', 'role' => $role, 'is_active' => true]);
    tenancy()->end();
    $this->actingAs($user, 'web')->withSession(['tenant_context_id' => $tenant->id])->get($base.'/products/export')->assertForbidden();
})->with(['cashier', 'technician']);

test('inventory export stays tenant-scoped and validates list filters', function (): void {
    [$tenantA, $adminA, $baseA] = inventoryExportFixture();
    Product::query()->create(['sku' => 'tenant-a', 'name' => 'Only A', 'price' => 10, 'cost' => 0, 'stock' => 1, 'is_active' => true]);
    tenancy()->end();
    [$tenantB, $adminB, $baseB] = inventoryExportFixture();
    Product::query()->create(['sku' => 'tenant-b', 'name' => 'Only B', 'price' => 20, 'cost' => 0, 'stock' => 2, 'is_active' => true]);
    tenancy()->end();
    $this->actingAs($adminA, 'web')->withSession(['tenant_context_id' => $tenantA->id]);
    $response = $this->get($baseA.'/products/export')->assertOk();
    expect($response->streamedContent())->toContain('Only A')->not->toContain('Only B');
    $this->getJson($baseA.'/products/export?sort=untrusted')->assertUnprocessable()->assertJsonValidationErrors('sort');
    $this->get($baseB.'/products/export')->assertForbidden();
});

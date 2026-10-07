<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('shop admin inventory and sales lists paginate within their tenant', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('catalog_page_'.$suffix, 'catalog-page-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;

    initializeTestTenant($tenant);
    $now = now();
    $accessoriesId = DB::connection('tenant')->table('categories')->insertGetId([
        'name' => 'Accessories', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $componentsId = DB::connection('tenant')->table('categories')->insertGetId([
        'name' => 'Components', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $products = [];
    $sales = [];
    for ($number = 1; $number <= 21; $number++) {
        $products[] = [
            'sku' => 'PAGE-'.$number,
            'name' => 'Product '.$number,
            'category_id' => $number % 2 === 0 ? $accessoriesId : $componentsId,
            'price' => $number,
            'cost' => $number / 2,
            'stock' => $number,
            'uom' => $number % 2 === 0 ? 'Box' : 'Piece',
            'low_stock_threshold' => 2,
            'created_at' => $now->copy()->addSeconds($number),
            'updated_at' => $now,
        ];
        $sales[] = [
            'cashier_id' => $admin->id,
            'total_amount' => $number,
            'payment_method' => 'cash',
            'created_at' => $now->copy()->addSeconds($number),
            'updated_at' => $now,
        ];
    }
    DB::connection('tenant')->table('products')->insert($products);
    DB::connection('tenant')->table('sales')->insert($sales);
    $cashier = User::create([
        'name' => 'Test Cashier',
        'email' => 'cashier@'.$tenant->domains->first()->domain,
        'password' => 'password',
        'role' => 'cashier',
        'is_active' => true,
    ]);
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?per_page=15&page=2')
        ->assertOk()
        ->assertViewHas('products', fn ($page) => $page->perPage() === 15
            && $page->currentPage() === 2 && $page->count() === 6 && $page->total() === 21)
        ->assertSee('Shop Admin Inventory')
        ->assertSee('Low Stock')
        ->assertSee('Rows per page')
        ->assertDontSee('Search products, sales, repairs');

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?q=PAGE-21&per_page=15')
        ->assertOk()
        ->assertViewHas('products', fn ($page) => $page->perPage() === 15
            && $page->total() === 1 && $page->first()->sku === 'PAGE-21')
        ->assertSee('Search SKU, product, or category')
        ->assertSee('name="q" value="PAGE-21"', false)
        ->assertSee('inventory-table-gutter');

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?q=Product%201&per_page=10&page=2')
        ->assertOk()
        ->assertViewHas('products', fn ($page) => $page->perPage() === 10
            && $page->total() === 11 && $page->currentPage() === 2 && $page->count() === 1)
        ->assertSee('name="q" value="Product 1"', false);

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/sales?per_page=15&page=2')
        ->assertOk()
        ->assertViewHas('sales', fn ($page) => $page->perPage() === 15
            && $page->currentPage() === 2 && $page->count() === 6 && $page->total() === 21)
        ->assertSee('Shop Admin Sales')
        ->assertSee('231.00');

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?per_page=500')
        ->assertOk()
        ->assertViewHas('products', fn ($page) => $page->perPage() === 10 && $page->count() === 10);

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?sort=price&direction=desc&per_page=10&page=2')
        ->assertOk()
        ->assertViewHas('products', fn ($page) => $page->currentPage() === 2
            && $page->first()->sku === 'PAGE-11' && $page->total() === 21)
        ->assertSee('aria-sort="descending"', false)
        ->assertSee('name="sort" value="price"', false)
        ->assertSee('name="direction" value="desc"', false);

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?q=Product%202&sort=category&direction=asc')
        ->assertOk()
        ->assertViewHas('products', fn ($page) => $page->total() === 3
            && $page->first()->sku === 'PAGE-2')
        ->assertSee('sort=category', false);

    foreach (['sku', 'name', 'category', 'price', 'cost', 'stock', 'uom'] as $column) {
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get($baseUrl.'/products?sort='.$column.'&direction=asc')
            ->assertOk()
            ->assertViewHas('products', fn ($page) => $page->count() === 10);
    }

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?sort=products.price&direction=asc')
        ->assertSessionHasErrors('sort');

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/sales')
        ->assertOk()
        ->assertViewHas('sales', fn ($page) => $page->perPage() === 10 && $page->total() === 0)
        ->assertSee('Cashier Sales')
        ->assertSee('Search products, sales, repairs');
});

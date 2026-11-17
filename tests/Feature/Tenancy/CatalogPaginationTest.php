<?php

use App\Models\Category;
use App\Models\Product;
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
        ->assertSee('Products Inventory')
        ->assertSee('Low Stock')
        ->assertSee('name="per_page" value="15"', false)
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
        ->assertSee('aria-sort="descending"', false);

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?q=Product%202&sort=category&direction=asc')
        ->assertOk()
        ->assertViewHas('products', fn ($page) => $page->total() === 3
            && $page->first()->sku === 'PAGE-2');

    foreach (['sku', 'name', 'category', 'price', 'stock', 'uom'] as $column) {
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get($baseUrl.'/products?sort='.$column.'&direction=asc')
            ->assertOk()
            ->assertViewHas('products', fn ($page) => $page->count() === 10);
    }

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?sort=products.price&direction=asc')
        ->assertSessionHasErrors('sort');

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?sort=price&direction=sideways')
        ->assertSessionHasErrors('direction');

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/sales')
        ->assertOk()
        ->assertViewHas('sales', fn ($page) => $page->perPage() === 10 && $page->total() === 0)
        ->assertViewHas('salesTotalAmount', fn ($total) => (float) $total === 0.0)
        ->assertSee('Cashier Sales')
        ->assertDontSee('Search products, sales, repairs');

    initializeTestTenant($tenant);
    DB::connection('tenant')->table('sales')->insert([
        'cashier_id' => $cashier->id,
        'total_amount' => 37,
        'payment_method' => 'cash',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    tenancy()->end();

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/sales')
        ->assertOk()
        ->assertViewHas('sales', fn ($page) => $page->total() === 1 && (float) $page->first()->total_amount === 37.0)
        ->assertViewHas('salesTotalAmount', fn ($total) => (float) $total === 37.0)
        ->assertSee('37.00')
        ->assertDontSee('231.00');
});

test('inventory search matches categories and low stock excludes services and archived products', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('catalog_search_'.$suffix, 'catalog-search-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;

    initializeTestTenant($tenant);
    $category = Category::create(['name' => 'Synthetic Paper Supplies']);
    $tracked = Product::create([
        'category_id' => $category->id,
        'sku' => 'SYN-PAPER',
        'name' => 'Synthetic A4 pack',
        'price' => 20,
        'stock' => 1,
        'low_stock_threshold' => 2,
        'tracks_stock' => true,
        'is_active' => true,
    ]);
    Product::create([
        'sku' => 'SYN-SERVICE',
        'name' => 'Synthetic print service',
        'price' => 10,
        'stock' => 0,
        'low_stock_threshold' => 0,
        'tracks_stock' => false,
        'is_active' => true,
    ]);
    Product::create([
        'sku' => 'SYN-ARCHIVED',
        'name' => 'Synthetic archived item',
        'price' => 10,
        'stock' => 0,
        'low_stock_threshold' => 2,
        'tracks_stock' => true,
        'is_active' => false,
    ]);
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?q=Paper%20Supplies&per_page=25')
        ->assertOk()
        ->assertViewHas('products', fn ($page) => $page->perPage() === 25
            && $page->total() === 1 && $page->first()->is($tracked))
        ->assertViewHas('lowStockCount', 1)
        ->assertViewHas('search', 'Paper Supplies')
        ->assertSee('SYN-PAPER')
        ->assertDontSee('SYN-SERVICE');

    $serviceResponse = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?q=SYN-SERVICE')
        ->assertOk()
        ->assertViewHas('products', fn ($page) => $page->total() === 1 && $page->first()->sku === 'SYN-SERVICE')
        ->assertViewHas('lowStockCount', 1)
        ->assertSee('Service — not tracked');
    expect(preg_match('/<[^>]+>\s*Low\s*<\/[^>]+>/u', $serviceResponse->getContent()))->toBe(0);

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/products?q='.str_repeat('x', 101))
        ->assertSessionHasErrors('q');
});

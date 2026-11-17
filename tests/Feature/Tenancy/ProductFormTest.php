<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\User;

beforeEach(function (): void {
    [$this->productTenant, $this->productManager] = provisionTestTenant('product-form', 'product-form.test');
    initializeTestTenant($this->productTenant);
    $this->productCashier = User::create(['name' => 'Cashier', 'email' => 'cashier@product-form.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    tenancy()->end();
    $this->productBase = 'http://'.$this->productTenant->domains->first()->domain;
});

function productPayload(array $overrides = []): array
{
    return array_merge(['name' => 'Synthetic product', 'price' => '12.50', 'stock' => 0, 'low_stock_threshold' => 0], $overrides);
}

function productManagerRequest($test)
{
    return $test->actingAs($test->productManager, 'web')->withSession(['tenant_context_id' => $test->productTenant->id]);
}

test('products can be created without a cost and with a blank sku or category', function (): void {
    foreach ([[], ['sku' => '', 'category_name' => '   ']] as $i => $fields) {
        productManagerRequest($this)->post($this->productBase.'/products', productPayload(array_merge(['name' => 'Item '.$i], $fields)))
            ->assertRedirect()->assertSessionHasNoErrors();
    }
    initializeTestTenant($this->productTenant);
    expect(Product::count())->toBe(2)->and(Category::count())->toBe(0);
    foreach (Product::all() as $product) {
        expect((float) $product->cost)->toBe(0.0)->and($product->sku)->toBeNull()->and($product->category_id)->toBeNull();
    }
});

test('category names create once and reuse existing names ignoring case and surrounding spaces', function (): void {
    productManagerRequest($this)->post($this->productBase.'/products', productPayload(['name' => 'First', 'category_name' => '  Accessories  ']))->assertSessionHasNoErrors();
    productManagerRequest($this)->post($this->productBase.'/products', productPayload(['name' => 'Second', 'category_name' => ' accessories ']))->assertSessionHasNoErrors();
    initializeTestTenant($this->productTenant);
    $category = Category::sole();
    expect($category->name)->toBe('Accessories')->and(Product::where('category_id', $category->id)->count())->toBe(2);
});

test('editing preserves historical cost and supports changing or clearing category', function (): void {
    initializeTestTenant($this->productTenant);
    $oldCategory = Category::create(['name' => 'Original']);
    $newCategory = Category::create(['name' => '  Parts  ']);
    $product = Product::create(['name' => 'Historical', 'price' => '10.00', 'cost' => '7.25', 'stock' => 0, 'low_stock_threshold' => 0, 'category_id' => $oldCategory->id]);
    tenancy()->end();
    $payload = productPayload(['name' => 'Updated', 'category_name' => ' parts ']);
    unset($payload['stock']);
    productManagerRequest($this)->put($this->productBase.'/products/'.$product->id, $payload)->assertSessionHasNoErrors();
    initializeTestTenant($this->productTenant);
    expect((float) $product->fresh()->cost)->toBe(7.25)->and((int) $product->fresh()->category_id)->toBe($newCategory->id)->and(Category::count())->toBe(2);
    tenancy()->end();
    productManagerRequest($this)->put($this->productBase.'/products/'.$product->id, array_merge($payload, ['category_name' => '']))->assertSessionHasNoErrors();
    initializeTestTenant($this->productTenant);
    expect((float) $product->fresh()->cost)->toBe(7.25)->and($product->fresh()->category_id)->toBeNull();
});

test('product forms reject cost and preserve historical cost', function (): void {
    initializeTestTenant($this->productTenant);
    $product = Product::create(['name' => 'Historical', 'price' => '10.00', 'cost' => '7.25', 'stock' => 0, 'low_stock_threshold' => 0]);
    tenancy()->end();
    productManagerRequest($this)->get($this->productBase.'/products/create')->assertOk()->assertDontSee('name="cost"', false);
    productManagerRequest($this)->get($this->productBase.'/products/'.$product->id.'/edit')->assertOk()->assertDontSee('name="cost"', false);
    productManagerRequest($this)->get($this->productBase.'/products?sort=cost')->assertSessionHasErrors('sort');
    productManagerRequest($this)->postJson($this->productBase.'/products', productPayload(['cost' => '1.00']))->assertUnprocessable()->assertJsonValidationErrors('cost');
    $payload = productPayload(['cost' => '1.00']);
    unset($payload['stock']);
    productManagerRequest($this)->putJson($this->productBase.'/products/'.$product->id, $payload)->assertUnprocessable()->assertJsonValidationErrors('cost');
    initializeTestTenant($this->productTenant);
    expect((float) $product->fresh()->cost)->toBe(7.25)->and(Product::count())->toBe(1);
});

test('invalid products do not create categories and duplicate skus are rejected', function (): void {
    initializeTestTenant($this->productTenant);
    Product::create(['name' => 'Existing', 'sku' => 'ABC-123', 'price' => 10, 'cost' => 0, 'stock' => 0, 'low_stock_threshold' => 0]);
    tenancy()->end();
    productManagerRequest($this)->post($this->productBase.'/products', productPayload(['sku' => ' abc-123 ', 'category_name' => 'Must not exist']))->assertSessionHasErrors('sku');
    productManagerRequest($this)->post($this->productBase.'/products', productPayload(['price' => '-1', 'category_name' => 'Also must not exist']))->assertSessionHasErrors('price');
    initializeTestTenant($this->productTenant);
    expect(Product::count())->toBe(1)->and(Category::count())->toBe(0);
});

test('a rejected stock tracking change rolls back a newly entered category', function (): void {
    initializeTestTenant($this->productTenant);
    $product = Product::create(['name' => 'Stocked item', 'price' => 10, 'cost' => 3, 'stock' => 2, 'low_stock_threshold' => 0]);
    tenancy()->end();
    $payload = productPayload(['tracks_stock' => false, 'category_name' => 'Rolled back']);
    unset($payload['stock']);
    productManagerRequest($this)->put($this->productBase.'/products/'.$product->id, $payload)->assertSessionHasErrors('tracks_stock');
    initializeTestTenant($this->productTenant);
    expect(Category::count())->toBe(0)->and($product->fresh()->category_id)->toBeNull();
});

test('legacy category id submissions remain supported', function (): void {
    initializeTestTenant($this->productTenant);
    $category = Category::create(['name' => 'Existing']);
    tenancy()->end();
    productManagerRequest($this)->post($this->productBase.'/products', productPayload(['category_id' => $category->id]))->assertSessionHasNoErrors();
    initializeTestTenant($this->productTenant);
    expect((int) Product::sole()->category_id)->toBe($category->id);
});

test('cashiers and sessions from another tenant cannot create products', function (): void {
    $this->actingAs($this->productCashier, 'web')->withSession(['tenant_context_id' => $this->productTenant->id])
        ->postJson($this->productBase.'/products', productPayload(['category_name' => 'Denied']))->assertForbidden();
    [$otherTenant] = provisionTestTenant('product-form-other', 'product-form-other.test');
    $otherBase = 'http://'.$otherTenant->domains->first()->domain;
    productManagerRequest($this)->postJson($otherBase.'/products', productPayload(['category_name' => 'Denied']))->assertForbidden();
    initializeTestTenant($otherTenant);
    expect(Product::count())->toBe(0)->and(Category::count())->toBe(0);
});

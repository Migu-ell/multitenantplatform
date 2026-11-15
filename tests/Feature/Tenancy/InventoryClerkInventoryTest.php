<?php

use App\Actions\Inventory\MoveProductStockAction;
use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('inventory clerk can edit permitted details and receive stock but cannot forge privileged operations', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('clerk_inventory_'.$suffix, 'clerk-inventory-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $clerk = User::create(['name' => 'Clerk', 'email' => 'clerk@'.$tenant->domains->first()->domain,
        'password' => 'password', 'role' => 'inventory_clerk', 'is_active' => true]);
    $product = Product::create(['sku' => 'SYN-CLERK', 'name' => 'Synthetic product', 'price' => '12.00',
        'cost' => '7.00', 'stock' => 5, 'low_stock_threshold' => 2, 'tracks_stock' => true, 'is_active' => true]);
    tenancy()->end();
    $base = 'http://'.$tenant->domains->first()->domain;
    $auth = fn () => $this->actingAs($clerk, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $auth()->get($base.'/products')->assertOk()->assertDontSee('Import products')->assertDontSee('Export CSV')->assertDontSee('Add Product');
    $auth()->get($base.'/products?sort=cost')->assertSessionHasErrors('sort');
    $auth()->get($base.'/settings')->assertOk();
    $auth()->get($base.'/products/'.$product->id.'/edit')->assertOk()->assertSee('Receive stock')->assertDontSee('Correct count')->assertDontSee('name="cost"', false)->assertDontSee('name="price"', false);
    $auth()->put($base.'/products/'.$product->id, ['name' => 'Changed product', 'category_name' => 'Synthetic category', 'low_stock_threshold' => 3])->assertRedirect();
    $auth()->put($base.'/products/'.$product->id, ['name' => 'Forged', 'low_stock_threshold' => 3, 'price' => '1.00'])->assertSessionHasErrors('price');
    $auth()->post($base.'/products/'.$product->id.'/stock', ['movement_type' => 'restock', 'quantity' => 2, 'expected_stock' => 5, 'reason' => 'Delivery 123', 'received_on' => now('Asia/Manila')->toDateString()])->assertSessionHasNoErrors()->assertRedirect();
    $auth()->post($base.'/products/'.$product->id.'/stock', ['movement_type' => 'restock', 'quantity' => 1, 'expected_stock' => 5, 'reason' => 'Delivery 124'])->assertSessionHasErrors('expected_stock');
    $auth()->post($base.'/products/'.$product->id.'/stock', ['movement_type' => 'count_correction', 'quantity' => 1, 'expected_stock' => 7, 'reason' => 'Forged correction'])->assertForbidden();
    $auth()->delete($base.'/products/'.$product->id)->assertForbidden();
    $auth()->get($base.'/products/create')->assertForbidden();
    initializeTestTenant($tenant);
    $product = Product::findOrFail($product->id);
    expect($product->stock)->toBe(7)->and($product->name)->toBe('Changed product')
        ->and((string) $product->price)->toBe('12.00');
    expect(fn () => app(MoveProductStockAction::class)->execute($product, ['movement_type' => 'restock', 'quantity' => -1, 'expected_stock' => 7, 'reason' => 'Bad quantity'], $clerk))->toThrow(ValidationException::class);
    $product->update(['is_active' => false]);
    expect(fn () => app(MoveProductStockAction::class)->execute($product, ['movement_type' => 'restock', 'quantity' => 1, 'expected_stock' => 7, 'reason' => 'Archived item'], $clerk))->toThrow(AuthorizationException::class);
    tenancy()->end();
});

test('direct stock action refuses foreign tenant actor and product even when ids overlap', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$first] = provisionTestTenant('clerk_origin_a_'.$suffix, 'clerk-origin-a-'.$suffix.'.test');
    [$second] = provisionTestTenant('clerk_origin_b_'.$suffix, 'clerk-origin-b-'.$suffix.'.test');
    initializeTestTenant($first);
    $foreignActor = User::create(['name' => 'Clerk', 'email' => 'clerk@a.test', 'password' => 'password', 'role' => 'inventory_clerk', 'is_active' => true]);
    $foreignProduct = Product::create(['name' => 'A', 'price' => 1, 'stock' => 1, 'is_active' => true]);
    tenancy()->end();
    initializeTestTenant($second);
    $localActor = User::create(['name' => 'Clerk', 'email' => 'clerk@b.test', 'password' => 'password', 'role' => 'inventory_clerk', 'is_active' => true]);
    $localProduct = Product::create(['name' => 'B', 'price' => 1, 'stock' => 1, 'is_active' => true]);
    $data = ['movement_type' => 'restock', 'quantity' => 1, 'expected_stock' => 1, 'reason' => 'Delivery'];
    expect(fn () => app(MoveProductStockAction::class)->execute($localProduct, $data, $foreignActor))->toThrow(HttpException::class)
        ->and(fn () => app(MoveProductStockAction::class)->execute($foreignProduct, $data, $localActor))->toThrow(HttpException::class);
    tenancy()->end();
});

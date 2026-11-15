<?php

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('clerk entry points restrict access to inventory and record attributed descriptive edits', function (): void {
    [$tenant] = provisionTestTenant('clerk-access', 'clerk-access.test');
    initializeTestTenant($tenant);
    $clerk = User::create([
        'name' => 'Synthetic Clerk', 'username' => 'inventory_access',
        'password' => 'Synthetic password', 'role' => 'inventory_clerk', 'is_active' => true,
    ]);
    $product = Product::create([
        'name' => 'Synthetic Cable', 'sku' => 'CLERK-ACCESS', 'price' => '12.00', 'cost' => '7.00',
        'stock' => 5, 'low_stock_threshold' => 2, 'is_active' => true,
    ]);
    tenancy()->end();
    $base = 'http://clerk-access.test';
    $this->actingAs($clerk, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->get($base.'/dashboard')->assertRedirect($base.'/products');
    $this->get($base.'/products')->assertOk()->assertSee('Inventory Clerk')
        ->assertDontSee('href="'.$base.'/analytics"', false)->assertDontSee('href="'.$base.'/staff"', false);
    $this->getJson($base.'/page-summary/products')->assertOk()
        ->assertJsonPath('data.0.label', 'Active Products');
    $this->get($base.'/settings')->assertOk()->assertSee('Inventory Clerk')
        ->assertDontSee('name="stock_movement_threshold"', false);
    foreach (['sales', 'sales/create', 'staff', 'analytics', 'quotations', 'rma', 'repair-jobs',
        'customers', 'products/export', 'import', 'page-summary/dashboard', 'page-summary/sales'] as $path) {
        $this->getJson($base.'/'.$path)->assertForbidden();
    }
    $this->post($base.'/products', ['name' => 'Forbidden new product'])->assertForbidden();
    $this->put($base.'/settings/stock-movement', ['stock_movement_threshold' => 25])->assertForbidden();

    $allowed = ['name' => 'Cable after review', 'category_name' => 'Accessories', 'low_stock_threshold' => 3];
    foreach (['price' => '1.00', 'cost' => '1.00', 'stock' => 100, 'sku' => 'NEW-SKU',
        'tracks_stock' => false, 'is_active' => true, 'uom' => 'box', 'alt_uom' => 'pack',
        'alt_factor' => 10, 'alt_price' => '5.00', 'warranty_days' => 10] as $field => $value) {
        $this->putJson($base.'/products/'.$product->id, $allowed + [$field => $value])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    $emptyRestrictedFields = [
        'price' => null, 'cost' => null, 'stock' => null, 'sku' => '', 'tracks_stock' => null,
        'is_active' => null, 'uom' => null, 'alt_uom' => null, 'alt_factor' => null,
        'alt_price' => null, 'warranty_days' => null,
    ];
    $this->putJson($base.'/products/'.$product->id, $allowed + $emptyRestrictedFields)
        ->assertUnprocessable()->assertJsonValidationErrors(array_keys($emptyRestrictedFields));
    $this->put($base.'/products/'.$product->id, $allowed)->assertSessionHasNoErrors()->assertRedirect();
    $event = DB::connection('central')->table('tenant_activity_logs')
        ->where('tenant_id', $tenant->id)->where('route_name', 'app.products.update')
        ->where('outcome', 'completed')->latest('id')->first();
    expect($event)->not->toBeNull()->and($event->actor_role)->toBe('inventory_clerk')
        ->and((int) $event->actor_id)->toBe($clerk->id);
    $details = json_decode($event->details, true, flags: JSON_THROW_ON_ERROR);
    $record = collect($details['records'])->firstWhere('type', 'Product');
    expect($record['fields']['name']['before'])->toBe('Synthetic Cable')
        ->and($record['fields']['name']['after'])->toBe('Cable after review')
        ->and($record['fields'])->toHaveKeys(['category_id', 'low_stock_threshold']);
});

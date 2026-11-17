<?php

use App\Actions\Sales\BuildOfflineCatalogAction;
use App\Models\Product;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('delegated creation follows the permission matrix and owner activation protects a changed draft', function (): void {
    [$tenant, $admin] = provisionTestTenant('delegated-products', 'delegated-products.test');
    initializeTestTenant($tenant);
    $clerk = User::create([
        'name' => 'Synthetic Clerk', 'username' => 'delegated_clerk', 'password' => 'Synthetic password',
        'role' => 'inventory_clerk', 'is_active' => true,
    ]);
    tenancy()->end();
    $base = 'http://delegated-products.test';
    $asClerk = fn () => $this->actingAs($clerk, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $data = ['name' => 'Draft cable', 'sku' => 'DRAFT-CABLE', 'stock' => 5,
        'low_stock_threshold' => 2, 'uom' => 'piece', 'tracks_stock' => true];

    $asClerk()->get($base.'/products/create')->assertForbidden();
    $asClerk()->postJson($base.'/products', $data)->assertForbidden();
    initializeTestTenant($tenant);
    $clerk->forceFill(['can_create_products' => true])->save();
    tenancy()->end();
    $asClerk()->get($base.'/products/create')->assertOk()->assertSee('Save draft')
        ->assertSee('name="name"', false)->assertSee('name="sku"', false)->assertDontSee('name="price"', false);
    foreach (['price' => null, 'cost' => '2.00', 'is_draft' => false, 'is_active' => true] as $field => $value) {
        $asClerk()->postJson($base.'/products', $data + [$field => $value])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    $asClerk()->post($base.'/products', $data)->assertSessionHasNoErrors()->assertRedirect();
    initializeTestTenant($tenant);
    $draft = Product::where('sku', 'DRAFT-CABLE')->sole();
    expect($draft->is_draft)->toBeTrue()->and((bool) $draft->is_active)->toBeFalse()
        ->and((int) $draft->stock)->toBe(5)->and((string) $draft->price)->toBe('0.00');
    expect(StockLog::where('product_id', $draft->id)->sole()->action_by)->toBe($clerk->id);
    expect(app(BuildOfflineCatalogAction::class)->execute()['data'])->toBe([]);
    $review = $draft->draftReviewToken();
    tenancy()->end();
    $edit = $base.'/products/'.$draft->id;
    $asClerk()->get($base.'/products?status=draft')->assertOk()->assertSee('Draft cable')
        ->assertSee('Pending activation');
    $asClerk()->putJson($edit, ['name' => 'Forged', 'low_stock_threshold' => 2,
        'activate' => 1, 'price' => 8])->assertUnprocessable();
    $asClerk()->put($edit, ['name' => 'Reviewed cable', 'low_stock_threshold' => 3])
        ->assertSessionHasNoErrors()->assertRedirect();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    $this->get($edit.'/edit')->assertOk()->assertSee('Save and activate');
    $activation = ['name' => 'Reviewed cable', 'price' => '12.50',
        'low_stock_threshold' => 3, 'activate' => '1', 'expected_review' => $review];
    $this->putJson($edit, $activation)->assertUnprocessable()->assertJsonValidationErrors('activate');
    $this->from($edit.'/edit')->put($edit, $activation)->assertSessionHasErrors('activate');
    $this->get($edit.'/edit')->assertOk()->assertSee('name="expected_review" value="'.$review.'"', false);
    initializeTestTenant($tenant);
    $current = $draft->fresh();
    expect($current->is_draft)->toBeTrue()->and((bool) $current->is_active)->toBeFalse();
    $activation['expected_review'] = $current->draftReviewToken();
    tenancy()->end();
    $this->put($edit, $activation)->assertSessionHasNoErrors()->assertRedirect();
    $staleSave = $activation;
    unset($staleSave['activate']);
    $staleSave['name'] = 'Stale draft edit';
    $this->putJson($edit, $staleSave)->assertUnprocessable()->assertJsonValidationErrors('activate');
    initializeTestTenant($tenant);
    expect($draft->fresh()->is_draft)->toBeFalse()->and((bool) $draft->fresh()->is_active)->toBeTrue();
    expect(app(BuildOfflineCatalogAction::class)->execute()['data'][0]['price'])->toBe('12.50');
    expect(StockLog::where('product_id', $draft->id)->count())->toBe(1);
    $clerk->forceFill(['can_manage_pricing' => true])->save();
    // Previously migrated databases may still have this retired column.
    DB::connection('tenant')->table('users')->where('id', $clerk->id)->update(['pricing_requires_approval' => true]);
    tenancy()->end();
    $asClerk()->get($base.'/products/create')->assertOk()->assertSee('name="price"', false)->assertDontSee('name="cost"', false);
    $asClerk()->postJson($base.'/products', array_replace($data, ['sku' => 'REJECTED', 'price' => '15.00', 'cost' => '8.00']))->assertUnprocessable()->assertJsonValidationErrors('cost');
    $asClerk()->post($base.'/products', array_replace($data, ['sku' => 'READY', 'name' => 'Ready cable',
        'price' => '15.00']))->assertSessionHasNoErrors()->assertRedirect();
    initializeTestTenant($tenant);
    $ready = Product::where('sku', 'READY')->sole();
    expect($ready->is_draft)->toBeFalse()->and((bool) $ready->is_active)->toBeTrue();
    expect((string) $ready->cost)->toBe('0.00');
    $ready->forceFill(['cost' => '8.50'])->save();
    $clerk->forceFill(['can_create_products' => false])->save();
    tenancy()->end();
    $asClerk()->get($base.'/products/create')->assertForbidden();
    $asClerk()->get($base.'/products/'.$ready->id.'/edit')->assertOk()->assertDontSee('name="cost"', false);
    $asClerk()->putJson($base.'/products/'.$ready->id, ['name' => 'Ready cable', 'low_stock_threshold' => 2,
        'price' => '16.00', 'cost' => '1.00'])->assertUnprocessable()->assertJsonValidationErrors('cost');
    $asClerk()->put($base.'/products/'.$ready->id, ['name' => 'Ready cable', 'low_stock_threshold' => 2,
        'price' => '16.00'])->assertSessionHasNoErrors()->assertRedirect();
    $asClerk()->get($base.'/notifications')->assertNotFound();
    $asClerk()->get($base.'/price-requests/1')->assertNotFound();
    initializeTestTenant($tenant);
    expect((string) $ready->fresh()->price)->toBe('16.00')->and((string) $ready->fresh()->cost)->toBe('8.50');
    $clerk->forceFill(['can_manage_pricing' => false])->save();
    tenancy()->end();
    $asClerk()->putJson($base.'/products/'.$ready->id, ['name' => 'Ready cable', 'low_stock_threshold' => 2,
        'price' => '1.00'])->assertUnprocessable()->assertJsonValidationErrors('price');
    $asClerk()->get($base.'/products?status=archived')->assertOk()->assertDontSee('Ready cable');
});

test('clerk permissions and draft access are isolated between shops with matching ids', function (): void {
    [$first, $owner] = provisionTestTenant('draft-isolation-a', 'draft-isolation-a.test');
    [$second] = provisionTestTenant('draft-isolation-b', 'draft-isolation-b.test');
    initializeTestTenant($first);
    $firstProduct = Product::create(['name' => 'First shop draft', 'price' => 0, 'stock' => 0, 'is_active' => false]);
    $firstProduct->forceFill(['is_draft' => true])->save();
    $clerk = User::create(['name' => 'Clerk', 'username' => 'same-clerk', 'password' => 'password', 'role' => 'inventory_clerk', 'is_active' => true]);
    $clerk->forceFill(['can_create_products' => true, 'can_manage_pricing' => true])->save();
    tenancy()->end();
    initializeTestTenant($second);
    $secondProduct = Product::create(['name' => 'Other shop draft', 'price' => 0, 'stock' => 0, 'is_active' => false]);
    $secondProduct->forceFill(['is_draft' => true])->save();
    tenancy()->end();
    $this->actingAs($clerk, 'web')->withSession(['tenant_context_id' => $first->id])
        ->get('http://draft-isolation-b.test/products/'.$secondProduct->id.'/edit')->assertForbidden();
    $this->actingAs($owner, 'web')->withSession(['tenant_context_id' => $first->id])
        ->get('http://draft-isolation-a.test/products?status=draft')->assertOk()
        ->assertSee('First shop draft')->assertDontSee('Other shop draft');
});

<?php

use App\Models\User;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Facades\DB;

test('the shop admin can grant and revoke product permissions for each clerk', function (): void {
    [$tenant, $admin, $password] = provisionTestTenant('staff-product-grants', 'staff-product-grants.test');
    $base = 'http://staff-product-grants.test';
    $assigned = 'Assigned clerk password 123!';
    $identity = ['name' => 'Synthetic Clerk', 'username' => 'stock_clerk', 'role' => 'inventory_clerk'];
    $credentials = ['password' => $assigned, 'password_confirmation' => $assigned];

    $this->post($base.'/login', ['email' => $admin->email, 'password' => $password])->assertRedirect('/dashboard');
    $this->get($base.'/staff/create')->assertOk()->assertSee('Add products')->assertSee('Manage pricing');
    $this->post($base.'/staff', $identity + $credentials + [
        'can_create_products' => '1',
    ])->assertRedirect($base.'/staff');
    $this->post($base.'/staff', array_replace($identity, ['username' => 'second_clerk']) + $credentials)
        ->assertRedirect($base.'/staff');

    initializeTestTenant($tenant);
    $clerk = User::query()->where('username', 'stock_clerk')->firstOrFail();
    $otherClerk = User::query()->where('username', 'second_clerk')->firstOrFail();
    expect($clerk->permitsProductCreation())->toBeTrue()
        ->and($clerk->permitsProductPricing())->toBeFalse()
        ->and($otherClerk->permitsProductCreation())->toBeFalse()
        ->and($otherClerk->permitsProductPricing())->toBeFalse();
    tenancy()->end();

    $path = $base.'/staff/'.$clerk->id;
    $this->get($base.'/staff')->assertOk()->assertSee('Can add product drafts');
    $this->get($path.'/edit')->assertOk()->assertSee('Add products')->assertSee('Manage pricing');
    $this->put($path, $identity + ['can_manage_pricing' => '1'])->assertRedirect($base.'/staff');
    $this->get($base.'/staff')->assertOk()->assertSee('Can add products and manage pricing');

    $this->put($path, $identity + ['can_create_products' => '0'])->assertRedirect($base.'/staff');
    initializeTestTenant($tenant);
    expect($clerk->fresh()->permitsProductCreation())->toBeFalse()
        ->and($clerk->fresh()->permitsProductPricing())->toBeTrue();
    tenancy()->end();

    $cashier = array_replace($identity, ['role' => 'cashier']);
    $this->put($path, $cashier + ['can_create_products' => '1', 'can_manage_pricing' => '1'])
        ->assertSessionHasErrors(['can_create_products', 'can_manage_pricing']);
    $this->put($path, $cashier)->assertRedirect($base.'/staff');
    initializeTestTenant($tenant);
    expect($clerk->fresh()->role)->toBe('cashier')
        ->and($clerk->fresh()->can_create_products)->toBeFalse()
        ->and($clerk->fresh()->can_manage_pricing)->toBeFalse();
    tenancy()->end();

    $this->put($path, $identity)->assertRedirect($base.'/staff');
    initializeTestTenant($tenant);
    expect($clerk->fresh()->permitsProductCreation())->toBeFalse()
        ->and($clerk->fresh()->permitsProductPricing())->toBeFalse();
    tenancy()->end();
});

test('an inventory clerk cannot grant themself product permissions', function (): void {
    [$tenant] = provisionTestTenant('staff-product-self-grant', 'staff-product-self-grant.test');
    $base = 'http://staff-product-self-grant.test';
    $identity = ['name' => 'Synthetic Clerk', 'username' => 'stock_clerk', 'role' => 'inventory_clerk'];
    $password = 'Synthetic clerk password';
    initializeTestTenant($tenant);
    $clerk = User::create($identity + ['password' => $password, 'is_active' => true]);
    expect($clerk->isFillable('can_create_products'))->toBeFalse()
        ->and($clerk->isFillable('can_manage_pricing'))->toBeFalse();
    tenancy()->end();

    $this->post($base.'/login', ['email' => $clerk->username, 'password' => $password])->assertRedirect();
    $this->get($base.'/staff/'.$clerk->id.'/edit')->assertForbidden();
    $this->put($base.'/staff/'.$clerk->id, $identity + ['can_create_products' => '1', 'can_manage_pricing' => '1'])
        ->assertForbidden();
    $this->post($base.'/staff', $identity + [
        'password' => $password, 'password_confirmation' => $password,
        'can_create_products' => '1', 'can_manage_pricing' => '1',
    ])->assertForbidden();

    initializeTestTenant($tenant);
    expect($clerk->fresh()->can_create_products)->toBeFalse()
        ->and($clerk->fresh()->can_manage_pricing)->toBeFalse();
    tenancy()->end();
});

test('delegation and draft migrations preserve existing rows and guard rollback', function (): void {
    [$tenant] = provisionTestTenant('staff-product-schema', 'staff-product-schema.test');
    $connectionName = 'tenant_migration';
    $configKey = "database.connections.{$connectionName}";
    $original = config($configKey);
    $previousDefault = DB::getDefaultConnection();
    $connection = $original;
    unset($connection['url']);
    $connection['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);

    try {
        DB::purge($connectionName);
        config()->set($configKey, $connection);
        DB::setDefaultConnection($connectionName);
        $permissions = require database_path('migrations/tenant/2026_11_07_142412_add_product_permissions_to_tenant_users.php');
        $draft = require database_path('migrations/tenant/2026_11_07_142414_add_is_draft_to_tenant_products.php');
        $permissions->down();
        $draft->down();

        $clerkId = DB::table('users')->insertGetId([
            'name' => 'Existing Clerk', 'role' => 'inventory_clerk', 'password' => 'synthetic', 'is_active' => false,
        ]);
        $productId = DB::table('products')->insertGetId([
            'name' => 'Existing Product', 'stock' => 17, 'price' => 100, 'cost' => 50,
        ]);
        $clerk = fn () => (array) DB::table('users')->find($clerkId);
        $product = fn () => (array) DB::table('products')->find($productId);
        $clerkBefore = $clerk();
        $productBefore = $product();

        $permissions->up();
        $draft->up();
        expect($clerk())->toBe($clerkBefore + ['can_create_products' => 0, 'can_manage_pricing' => 0])
            ->and($product())->toBe($productBefore + ['is_draft' => 0]);

        DB::table('users')->where('id', $clerkId)->update(['can_manage_pricing' => true]);
        DB::table('products')->where('id', $productId)->update(['is_draft' => true]);
        expect(fn () => $permissions->down())->toThrow(RuntimeException::class, 'Revoke delegated product permissions')
            ->and(fn () => $draft->down())->toThrow(RuntimeException::class, 'Resolve existing product drafts');
        expect($clerk())->toBe($clerkBefore + ['can_create_products' => 0, 'can_manage_pricing' => 1])
            ->and($product())->toBe($productBefore + ['is_draft' => 1]);
    } finally {
        DB::setDefaultConnection($previousDefault);
        DB::purge($connectionName);
        config()->set($configKey, $original);
    }
});

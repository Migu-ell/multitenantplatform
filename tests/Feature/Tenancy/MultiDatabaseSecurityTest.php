<?php

use App\Models\Category;
use App\Models\CentralUser;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\DemoSalesSeeder;
use Database\Seeders\InitialDataSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

uses(DatabaseMigrations::class);

test('provisioning creates and migrates an isolated database with one shop admin', function (): void {
    [$tenant, $admin] = provisionTestTenant('provisioning', 'provisioning.test');

    expect($tenant->database()->manager()->databaseExists($tenant->database()->getName()))->toBeTrue();

    initializeTestTenant($tenant);

    expect(DB::connection('tenant')->getDatabaseName())->toBe($tenant->database()->getName())
        ->and(DB::connection('tenant')->getDatabaseName())->not->toBe(DB::connection('central')->getDatabaseName())
        ->and(Schema::connection('tenant')->hasTable('products'))->toBeTrue()
        ->and(Schema::connection('tenant')->hasColumn('products', 'tenant_id'))->toBeFalse()
        ->and($admin->role)->toBe('shop_admin')
        ->and(User::query()->where('role', 'shop_admin')->count())->toBe(1);

    tenancy()->end();

    expect(Schema::connection('central')->hasTable('products'))->toBeFalse();
});

test('tenant domains select different databases even when primary keys are identical', function (): void {
    [$tenantA, $adminA] = provisionTestTenant('shop_a', 'shop-a.test');
    [$tenantB] = provisionTestTenant('shop_b', 'shop-b.test');

    initializeTestTenant($tenantA);
    $productA = Product::query()->create(productAttributes('A-only cable'));

    initializeTestTenant($tenantB);
    $productB = Product::query()->create(productAttributes('B-only cable'));

    expect($productA->id)->toBe($productB->id);

    tenancy()->end();
    $this->actingAs($adminA, 'web')
        ->withSession(['tenant_context_id' => 'shop_a'])
        ->get("http://shop-a.test/products/{$productB->id}/edit")
        ->assertOk()
        ->assertSee('A-only cable')
        ->assertDontSee('B-only cable');

    $this->actingAs($adminA, 'web')
        ->withSession(['tenant_context_id' => 'shop_a'])
        ->patch("http://shop-a.test/products/{$productB->id}", productAttributes('A edited'))
        ->assertRedirect('/products');

    $this->actingAs($adminA, 'web')
        ->withSession(['tenant_context_id' => 'shop_a'])
        ->delete("http://shop-a.test/products/{$productB->id}")
        ->assertRedirect('/products');

    initializeTestTenant($tenantA);
    expect(Product::query()->findOrFail($productA->id)->name)->toBe('A edited')
        ->and((bool) Product::query()->findOrFail($productA->id)->is_active)->toBeFalse();

    initializeTestTenant($tenantB);
    expect(Product::query()->findOrFail($productB->id)->name)->toBe('B-only cable')
        ->and((bool) Product::query()->findOrFail($productB->id)->is_active)->toBeTrue();
});

test('tenant auth rejects inactive tenants inactive users and a mismatched tenant session', function (): void {
    [$tenant, $admin, $password] = provisionTestTenant('auth_tenant', 'auth-tenant.test');

    tenancy()->end();
    $this->post('http://auth-tenant.test/login', ['email' => $admin->email, 'password' => $password])
        ->assertRedirect('/dashboard')
        ->assertSessionHas('tenant_context_id', 'auth_tenant');

    auth('web')->logout();
    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => 'some-other-tenant'])
        ->get('http://auth-tenant.test/dashboard')
        ->assertForbidden();
    $this->assertGuest('web');

    initializeTestTenant($tenant);
    $admin->update(['is_active' => false]);
    tenancy()->end();

    $this->post('http://auth-tenant.test/login', ['email' => $admin->email, 'password' => $password])
        ->assertSessionHasErrors('email');

    $tenant->update(['status' => 'inactive']);
    $this->post('http://auth-tenant.test/login', ['email' => $admin->email, 'password' => $password])
        ->assertSessionHasErrors('email');
});

test('central and tenant credentials and guards are domain separated', function (): void {
    [$tenant, $admin, $password] = provisionTestTenant('guard_tenant', 'guard-tenant.test', [
        'email' => 'same@example.test',
    ]);
    CentralUser::query()->create([
        'name' => 'Central Admin',
        'email' => 'same@example.test',
        'password' => $password,
        'role' => 'super_admin',
        'is_active' => true,
    ]);

    $this->post('http://localhost/admin/login', ['email' => 'same@example.test', 'password' => $password])
        ->assertRedirect(route('admin.dashboard', absolute: false));
    $this->assertAuthenticated('central');
    $this->assertGuest('web');

    auth('central')->logout();
    $this->post('http://guard-tenant.test/login', ['email' => $admin->email, 'password' => $password])
        ->assertRedirect('/dashboard');
    $this->assertAuthenticated('web');
    $this->assertGuest('central');

    initializeTestTenant($tenant);
    expect(auth('web')->user()->getConnectionName())->toBe('tenant');
});

test('policies enforce roles and tenant rate limit keys cannot collide', function (): void {
    [$tenantA, $adminA] = provisionTestTenant('rate_a', 'rate-a.test');
    [$tenantB] = provisionTestTenant('rate_b', 'rate-b.test');

    initializeTestTenant($tenantA);
    $cashier = User::query()->create([
        'name' => 'Cashier', 'email' => 'cashier@rate-a.test', 'password' => 'password',
        'role' => 'cashier', 'is_active' => true,
    ]);
    $product = Product::query()->create(productAttributes('Policy product'));

    expect(Gate::forUser($adminA)->allows('update', $product))->toBeTrue()
        ->and(Gate::forUser($cashier)->allows('update', $product))->toBeFalse();

    $requestA = Request::create('/products/1', 'PATCH');
    $requestA->setUserResolver(fn () => $adminA);
    $limitA = RateLimiter::limiter('tenant-writes')($requestA);

    initializeTestTenant($tenantB);
    $requestB = Request::create('/products/1', 'PATCH');
    $requestB->setUserResolver(fn () => $adminA);
    $limitB = RateLimiter::limiter('tenant-writes')($requestB);

    expect($limitA->key)->not->toBe($limitB->key)
        ->and($limitA->key)->toContain('rate_a')
        ->and($limitB->key)->toContain('rate_b');
});

test('initial data seeder creates one idempotent central super administrator', function (): void {
    config()->set('app.super_admin', [
        'name' => 'Seeded Central Admin',
        'email' => 'seeded-central@example.test',
        'password' => 'central-password',
    ]);

    (new InitialDataSeeder)->run();
    (new InitialDataSeeder)->run();

    $admin = CentralUser::query()->where('email', 'seeded-central@example.test')->sole();

    expect($admin->getConnectionName())->toBe('central')
        ->and($admin->role)->toBe('super_admin')
        ->and(Hash::check('central-password', $admin->password))->toBeTrue()
        ->and(CentralUser::query()->where('email', $admin->email)->count())->toBe(1);
});

test('demo sales seeder requires tenant context and remains isolated and idempotent', function (): void {
    [$tenantA] = provisionTestTenant('seed_a', 'seed-a.test');
    [$tenantB] = provisionTestTenant('seed_b', 'seed-b.test');
    $seeder = new DemoSalesSeeder;

    tenancy()->end();
    $seeder->run();

    initializeTestTenant($tenantA);
    $category = Category::query()->create(['name' => 'Printing Services']);
    Product::query()->create([
        ...productAttributes('Color Service'),
        'category_id' => $category->id,
    ]);
    config()->set([
        'demo-sales.start' => '2026-07-06',
        'demo-sales.end' => '2026-07-06',
        'demo-sales.recent_start' => '2026-07-07',
        'demo-sales.recent_end' => '2026-07-06',
        'demo-sales.recent_xerox_units' => 0,
        'demo-sales.recent_hardware_units' => 0,
        'demo-sales.hardware_boost_units' => 0,
    ]);

    $seeder->run();
    $firstRunCount = Sale::query()->count();
    $seeder->run();

    expect($firstRunCount)->toBeGreaterThan(0)
        ->and(Sale::query()->count())->toBe($firstRunCount)
        ->and(file_get_contents(database_path('seeders/DemoSalesSeeder.php')))->not->toContain('tenant_id');

    initializeTestTenant($tenantB);
    expect(Sale::query()->count())->toBe(0);
});

function productAttributes(string $name): array
{
    return [
        'category_id' => null,
        'sku' => strtolower(str_replace(' ', '-', $name)),
        'name' => $name,
        'price' => '10.00',
        'cost' => '5.00',
        'stock' => 3,
        'low_stock_threshold' => 1,
        'uom' => 'piece',
        'alt_uom' => null,
        'alt_factor' => 1,
        'alt_price' => null,
        'is_active' => true,
    ];
}

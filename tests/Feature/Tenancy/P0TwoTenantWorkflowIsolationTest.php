<?php

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Support\Sales\ProductSaleIdentity;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

test('two shops with matching ids and skus independently sync replay catalog and reports', function (): void {
    [$a, $adminA, $productA] = p0TwoTenantShop('a', 'A printing item', '10.00', 8);
    [$b, $adminB, $productB] = p0TwoTenantShop('b', 'B printing item', '20.00', 12);
    expect($productA->id)->toBe($productB->id)->and($productA->sku)->toBe($productB->sku)
        ->and($adminA->id)->toBe($adminB->id);
    $operation = (string) Str::uuid();

    foreach ([[$a, $adminA, $productA, '10.00', '11.20', 7], [$b, $adminB, $productB, '20.00', '22.40', 11]] as [$tenant, $admin, $product, $price, $total, $stock]) {
        $payload = p0TwoTenantSalePayload($operation, $product->id, $price, ProductSaleIdentity::version($product));
        $created = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->postJson(p0TwoTenantUrl($tenant, '/sales/offline-sync'), $payload)
            ->assertCreated()->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.total_amount', $total);
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->postJson(p0TwoTenantUrl($tenant, '/sales/offline-sync'), $payload)
            ->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.sale_id', $created->json('data.sale_id'));
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->getJson(p0TwoTenantUrl($tenant, '/sales/offline-catalog'))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', $product->name)
            ->assertJsonPath('data.0.stock', $stock)->assertJsonPath('data.0.price', $price);
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->getJson(p0TwoTenantUrl($tenant, '/dashboard/snapshot'))
            ->assertOk()->assertJsonPath('data.sales_today.amount', $total)
            ->assertJsonPath('data.sales_today.transaction_count', 1)
            ->assertJsonPath('data.recent_sales.0.amount', $total);
        initializeTestTenant($tenant);
        expect(Sale::query()->count())->toBe(1)->and(SaleItem::query()->count())->toBe(1)
            ->and(StockLog::query()->count())->toBe(1)->and($product->fresh()->stock)->toBe($stock)
            ->and(SaleItem::query()->sole()->name)->toBe($product->name);
        tenancy()->end();
        if ($tenant->id === $a->id) {
            initializeTestTenant($b);
            expect(Sale::query()->count())->toBe(0)->and(StockLog::query()->count())->toBe(0)
                ->and($productB->fresh()->stock)->toBe(12);
            tenancy()->end();
        }
    }

    config()->set('services.ml_forecasting_enabled', false);
    Http::preventStrayRequests();
    foreach ([[$a, $adminA, $productA, $productB], [$b, $adminB, $productB, $productA]] as [$tenant, $admin, $own, $other]) {
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get(p0TwoTenantUrl($tenant, '/sales'))->assertOk()
            ->assertViewHas('sales', fn ($sales) => $sales->count() === 1
                && $sales->first()->items->count() === 1
                && $sales->first()->items->first()->name === $own->name);
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get(p0TwoTenantUrl($tenant, '/analytics'))->assertOk()->assertSeeText($own->name)
            ->assertDontSeeText($other->name);
    }
    Http::assertNothingSent();
});

test('product routes resolve matching and foreign ids only in the requested shop', function (): void {
    [$a, $adminA, $productA] = p0TwoTenantShop('crud-a', 'A route item', '10.00', 8);
    [$b, $adminB, $productB] = p0TwoTenantShop('crud-b', 'B route item', '20.00', 12);
    initializeTestTenant($b);
    $foreignOnly = Product::query()->create(p0TwoTenantProduct('B exclusive item', '30.00', 9, ['id' => 200, 'sku' => 'B-EXCLUSIVE']));
    tenancy()->end();

    $this->actingAs($adminA, 'web')->withSession(['tenant_context_id' => $a->id])
        ->get(p0TwoTenantUrl($a, '/products/'.$productB->id.'/edit'))
        ->assertOk()->assertSee('A route item')->assertDontSee('B route item');
    $this->actingAs($adminA, 'web')->withSession(['tenant_context_id' => $a->id])
        ->put(p0TwoTenantUrl($a, '/products/'.$productB->id), [
            'name' => 'A updated route item', 'sku' => $productA->sku, 'price' => '11.00',
            'cost' => '5.00', 'low_stock_threshold' => 1, 'uom' => 'piece',
        ])->assertRedirect()->assertSessionHasNoErrors();
    foreach (['GET', 'PUT', 'DELETE'] as $method) {
        $path = '/products/'.$foreignOnly->id.($method === 'GET' ? '/edit' : '');
        $this->actingAs($adminA, 'web')->withSession(['tenant_context_id' => $a->id])
            ->json($method, p0TwoTenantUrl($a, $path), [])->assertNotFound();
    }
    $this->actingAs($adminA, 'web')->withSession(['tenant_context_id' => $a->id])
        ->postJson(p0TwoTenantUrl($a, '/sales/offline-sync'), p0TwoTenantSalePayload((string) Str::uuid(), $foreignOnly->id, '30.00'))
        ->assertConflict()->assertJsonFragment(['type' => 'product_unavailable', 'product_id' => $foreignOnly->id]);
    initializeTestTenant($a);
    expect($productA->fresh()->name)->toBe('A updated route item')->and(Sale::query()->count())->toBe(0);
    initializeTestTenant($b);
    expect($productB->fresh()->name)->toBe('B route item')->and($productB->fresh()->price)->toBe('20.00')
        ->and($foreignOnly->fresh()->stock)->toBe(9)->and(Sale::query()->count())->toBe(0);
});

test('cross host sessions reject reads and writes even when local user ids match', function (): void {
    [$a, $adminA, $productA] = p0TwoTenantShop('session-a', 'A session item', '10.00', 8);
    [$b, $adminB, $productB] = p0TwoTenantShop('session-b', 'B session item', '20.00', 12);
    expect($adminA->id)->toBe($adminB->id);
    foreach ([[$a, $adminA, $b], [$b, $adminB, $a]] as [$origin, $user, $destination]) {
        foreach (['/sales/offline-catalog', '/dashboard/snapshot', '/products', '/sales', '/import'] as $path) {
            $this->actingAs($user, 'web')->withSession(['tenant_context_id' => $origin->id])
                ->getJson(p0TwoTenantUrl($destination, $path))->assertForbidden();
        }
        $this->actingAs($user, 'web')->withSession(['tenant_context_id' => $origin->id])
            ->postJson(p0TwoTenantUrl($destination, '/sales/offline-sync'), p0TwoTenantSalePayload((string) Str::uuid(), 1, '10.00'))
            ->assertForbidden();
    }
    foreach ([[$a, $productA, 8], [$b, $productB, 12]] as [$tenant, $product, $stock]) {
        initializeTestTenant($tenant);
        expect(Sale::query()->count())->toBe(0)->and(StockLog::query()->count())->toBe(0)
            ->and($product->fresh()->stock)->toBe($stock);
    }
});

function p0TwoTenantShop(string $suffix, string $name, string $price, int $stock): array
{
    $id = 'p0_pair_'.str_replace('-', '_', $suffix).'_'.Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant($id, str_replace('_', '-', $id).'.test');
    initializeTestTenant($tenant);
    $product = Product::query()->create(p0TwoTenantProduct($name, $price, $stock));
    tenancy()->end();

    return [$tenant, $admin, $product];
}

function p0TwoTenantProduct(string $name, string $price, int $stock, array $overrides = []): array
{
    return array_replace([
        'sku' => 'P0-MATCHING-SKU', 'name' => $name, 'price' => $price, 'cost' => '5.00',
        'stock' => $stock, 'low_stock_threshold' => 1, 'uom' => 'piece', 'alt_factor' => 1, 'is_active' => true,
    ], $overrides);
}

function p0TwoTenantSalePayload(string $operation, int $productId, string $price, ?string $identity = null): array
{
    return [
        'client_operation_id' => $operation, 'payment_method' => 'cash', 'amount_paid' => '100.00',
        'discount' => '0.00', 'expected_tax_basis_points' => 1200,
        'cart_items' => [['id' => $productId, 'quantity' => 1, 'expected_unit_price' => $price,
            'expected_identity_version' => $identity ?? 'v1:'.str_repeat('a', 64),
        ]],
    ];
}

function p0TwoTenantUrl($tenant, string $path): string
{
    return 'http://'.$tenant->domains->first()->domain.$path;
}

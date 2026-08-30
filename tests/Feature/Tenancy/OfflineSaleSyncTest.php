<?php

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Support\Str;

test('sale screen receives an opaque offline owner key from authenticated tenant context', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        offlineTenantId('owner-key'),
        offlineDomain('owner-key'),
    );

    $response = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->get('http://'.$tenant->domains->first()->domain.'/sales/create')
        ->assertOk()
        ->assertViewHas('offlineOwnerKey');

    expect($response->viewData('offlineOwnerKey'))
        ->toMatch('/\A[a-f0-9]{64}\z/D');
});

test('offline catalog exposes only the safe active product snapshot to sale roles', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('catalog'), offlineDomain('catalog'));
    initializeTestTenant($tenant);

    $active = Product::query()->create(offlineProductAttributes('Offline active product', [
        'price' => '19.99',
        'stock' => 7,
    ]));
    Product::query()->create(offlineProductAttributes('Offline inactive product', [
        'is_active' => false,
    ]));
    $technician = User::query()->create([
        'name' => 'Offline Technician',
        'email' => 'offline-technician@'.$tenant->domains->first()->domain,
        'password' => 'password',
        'role' => 'technician',
        'is_active' => true,
    ]);
    tenancy()->end();

    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-catalog';
    $response = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($url)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $active->id)
        ->assertJsonPath('data.0.name', 'Offline active product')
        ->assertJsonPath('data.0.price', '19.99')
        ->assertJsonPath('data.0.stock', 7)
        ->assertJsonMissing(['name' => 'Offline inactive product'])
        ->assertHeader('Cache-Control', 'no-cache, no-store, private');

    expect(array_keys($response->json('data.0')))->toBe([
        'id', 'name', 'sku', 'price', 'stock', 'updated_at',
    ])->and($response->json('meta.version'))->toMatch('/\A[a-f0-9]{64}\z/')
        ->and($response->json('meta.generated_at'))->toBeString();

    $this->actingAs($technician, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($url)
        ->assertForbidden();
});

test('offline sale is recorded once with authoritative ledger values and safely replayed', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('replay'), offlineDomain('replay'));
    initializeTestTenant($tenant);

    $product = Product::query()->create(offlineProductAttributes('Offline replay product', [
        'price' => '19.99',
        'stock' => 5,
    ]));
    tenancy()->end();

    $operationId = (string) Str::uuid();
    $payload = offlineSalePayload($operationId, $product->id, [
        'amount_paid' => '50.00',
        'discount' => '0.01',
        'quantity' => 2,
        'expected_unit_price' => '19.99',
    ]) + [
        'tenant_id' => 'another-tenant',
        'cashier_id' => 999999,
        'total_amount' => '0.01',
    ];
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';

    $created = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertCreated()
        ->assertJsonPath('data.client_operation_id', $operationId)
        ->assertJsonPath('data.replayed', false)
        ->assertJsonPath('data.cashier_id', $admin->id)
        ->assertJsonPath('data.payment_method', 'cash')
        ->assertJsonPath('data.subtotal', '39.98')
        ->assertJsonPath('data.discount_amount', '0.01')
        ->assertJsonPath('data.vat_amount', '4.80')
        ->assertJsonPath('data.total_amount', '44.77')
        ->assertJsonPath('data.amount_paid', '50.00')
        ->assertJsonPath('data.change_amount', '5.23')
        ->assertJsonPath('data.items.0.product_id', $product->id)
        ->assertJsonPath('data.items.0.unit_price', '19.99')
        ->assertJsonPath('data.items.0.quantity', 2);

    $saleId = $created->json('data.sale_id');

    initializeTestTenant($tenant);
    $product->fresh()->update(['price' => '25.00']);
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertOk()
        ->assertJsonPath('data.sale_id', $saleId)
        ->assertJsonPath('data.replayed', true)
        ->assertJsonPath('data.items.0.unit_price', '19.99');

    initializeTestTenant($tenant);
    $sale = Sale::query()->findOrFail($saleId);

    expect(Sale::query()->count())->toBe(1)
        ->and(SaleItem::query()->count())->toBe(1)
        ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(1)
        ->and($product->fresh()->stock)->toBe(3)
        ->and($sale->cashier_id)->toBe($admin->id)
        ->and($sale->client_operation_id)->toBe($operationId)
        ->and($sale->toArray())->not->toHaveKey('client_payload_hash');
});

test('offline sale reports price inventory and idempotency conflicts without partial writes', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('conflict'), offlineDomain('conflict'));
    initializeTestTenant($tenant);

    $product = Product::query()->create(offlineProductAttributes('Offline conflict product', [
        'price' => '21.00',
        'stock' => 1,
    ]));
    tenancy()->end();

    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';
    $conflictedOperation = (string) Str::uuid();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, offlineSalePayload($conflictedOperation, $product->id, [
            'amount_paid' => '100.00',
            'quantity' => 2,
            'expected_unit_price' => '19.99',
        ]))
        ->assertConflict()
        ->assertJsonPath('code', 'sale_conflict')
        ->assertJsonPath('client_operation_id', $conflictedOperation)
        ->assertJsonFragment([
            'type' => 'price_changed',
            'product_id' => $product->id,
            'expected_unit_price' => '19.99',
            'current_unit_price' => '21.00',
        ])
        ->assertJsonFragment([
            'type' => 'insufficient_stock',
            'product_id' => $product->id,
            'requested_quantity' => 2,
            'available_stock' => 1,
        ]);

    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(0)
        ->and(SaleItem::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(1);
    $inactiveProduct = Product::query()->create(offlineProductAttributes('Offline inactive conflict', [
        'is_active' => false,
    ]));
    tenancy()->end();

    $unavailableOperation = (string) Str::uuid();
    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, [
            'client_operation_id' => $unavailableOperation,
            'payment_method' => 'cash',
            'amount_paid' => '100.00',
            'discount' => '0.00',
            'cart_items' => [
                [
                    'id' => $inactiveProduct->id,
                    'quantity' => 1,
                    'expected_unit_price' => '10.00',
                ],
                [
                    'id' => 999999999,
                    'quantity' => 1,
                    'expected_unit_price' => '10.00',
                ],
            ],
        ])
        ->assertConflict()
        ->assertJsonPath('code', 'sale_conflict')
        ->assertJsonFragment([
            'type' => 'product_inactive',
            'product_id' => $inactiveProduct->id,
            'requested_quantity' => 1,
        ])
        ->assertJsonFragment([
            'type' => 'product_unavailable',
            'product_id' => 999999999,
            'requested_quantity' => 1,
        ]);

    $operationId = (string) Str::uuid();
    $acceptedPayload = offlineSalePayload($operationId, $product->id, [
        'amount_paid' => '30.00',
        'expected_unit_price' => '21.00',
    ]);

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $acceptedPayload)
        ->assertCreated();

    initializeTestTenant($tenant);
    $otherCashier = User::query()->create([
        'name' => 'Other Offline Cashier',
        'email' => 'other-offline-cashier@'.$tenant->domains->first()->domain,
        'password' => 'password',
        'role' => 'cashier',
        'is_active' => true,
    ]);
    tenancy()->end();

    $this->actingAs($otherCashier, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $acceptedPayload)
        ->assertConflict()
        ->assertJsonPath('code', 'idempotency_conflict')
        ->assertJsonMissingPath('data');

    $changedPayload = $acceptedPayload;
    $changedPayload['amount_paid'] = '31.00';

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $changedPayload)
        ->assertConflict()
        ->assertJsonPath('code', 'idempotency_conflict')
        ->assertJsonPath('client_operation_id', $operationId)
        ->assertJsonCount(0, 'conflicts');

    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(1)
        ->and($product->fresh()->stock)->toBe(0);
});

test('offline sync validates the cash-only bounded request contract', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('validation'), offlineDomain('validation'));
    initializeTestTenant($tenant);
    $product = Product::query()->create(offlineProductAttributes('Offline validation product'));
    tenancy()->end();

    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';
    $payload = offlineSalePayload('not-a-uuid', $product->id, [
        'payment_method' => 'gcash',
        'expected_unit_price' => '10.001',
    ]);
    $payload['cart_items'][0]['name'] = 'Injected name';

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'client_operation_id',
            'payment_method',
            'cart_items.0',
            'cart_items.0.expected_unit_price',
        ]);
});

test('the same offline operation identifier remains isolated between tenant databases', function (): void {
    [$tenantA, $adminA] = provisionTestTenant(offlineTenantId('isolation-a'), offlineDomain('isolation-a'));
    [$tenantB, $adminB] = provisionTestTenant(offlineTenantId('isolation-b'), offlineDomain('isolation-b'));

    initializeTestTenant($tenantA);
    $productA = Product::query()->create(offlineProductAttributes('Tenant A offline product'));
    initializeTestTenant($tenantB);
    $productB = Product::query()->create(offlineProductAttributes('Tenant B offline product'));
    tenancy()->end();

    expect($productA->id)->toBe($productB->id);

    $operationId = (string) Str::uuid();
    $payload = offlineSalePayload($operationId, $productA->id);

    $this->actingAs($adminA, 'web')
        ->withSession(['tenant_context_id' => $tenantA->id])
        ->postJson('http://'.$tenantA->domains->first()->domain.'/sales/offline-sync', $payload)
        ->assertCreated()
        ->assertJsonPath('data.client_operation_id', $operationId);

    $this->actingAs($adminB, 'web')
        ->withSession(['tenant_context_id' => $tenantB->id])
        ->postJson('http://'.$tenantB->domains->first()->domain.'/sales/offline-sync', $payload)
        ->assertCreated()
        ->assertJsonPath('data.client_operation_id', $operationId);

    initializeTestTenant($tenantA);
    expect(Sale::query()->where('client_operation_id', $operationId)->count())->toBe(1)
        ->and(Product::query()->findOrFail($productA->id)->stock)->toBe(2);

    initializeTestTenant($tenantB);
    expect(Sale::query()->where('client_operation_id', $operationId)->count())->toBe(1)
        ->and(Product::query()->findOrFail($productB->id)->stock)->toBe(2);
});

function offlineTenantId(string $purpose): string
{
    return 'offline_'.$purpose.'_'.Str::lower(Str::random(8));
}

function offlineDomain(string $purpose): string
{
    return 'offline-'.$purpose.'-'.Str::lower(Str::random(8)).'.test';
}

function offlineProductAttributes(string $name, array $overrides = []): array
{
    return array_replace([
        'category_id' => null,
        'sku' => Str::slug($name).'-'.Str::lower(Str::random(6)),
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
    ], $overrides);
}

function offlineSalePayload(string $operationId, int $productId, array $overrides = []): array
{
    return [
        'client_operation_id' => $operationId,
        'payment_method' => $overrides['payment_method'] ?? 'cash',
        'amount_paid' => $overrides['amount_paid'] ?? '20.00',
        'discount' => $overrides['discount'] ?? '0.00',
        'cart_items' => [[
            'id' => $productId,
            'quantity' => $overrides['quantity'] ?? 1,
            'expected_unit_price' => $overrides['expected_unit_price'] ?? '10.00',
        ]],
    ];
}

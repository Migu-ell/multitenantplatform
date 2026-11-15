<?php

use App\Actions\Sales\RecordSaleAction;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use App\Support\Sales\ProductSaleIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

test('sale screen receives an opaque offline owner key from authenticated tenant context', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        offlineTenantId('owner-key'),
        offlineDomain('owner-key'),
    );

    $response = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->get('http://'.$tenant->domains->first()->domain.'/sales/create')
        ->assertOk()
        ->assertViewHas('offlineOwnerKey')
        ->assertViewHas('taxBasisPoints', 0);

    expect($response->viewData('offlineOwnerKey'))
        ->toMatch('/\A[a-f0-9]{64}\z/D');
});

test('offline catalog exposes only the safe active product snapshot to sale roles', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('catalog'), offlineDomain('catalog'));
    initializeTestTenant($tenant);

    $active = Product::query()->create(offlineProductAttributes('Offline active product', [
        'price' => '19.99',
        'stock' => 7,
        'tracks_expiry' => true,
    ]));
    $delivery = $active->stockDeliveries()->create([
        'received_on' => '2026-07-01', 'expires_on' => '2027-07-01', 'lot_code' => 'SYNTHETIC-LOT',
        'initial_quantity' => 9, 'remaining_quantity' => 7, 'source' => 'restock',
    ]);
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
        ->assertJsonPath('data.0.tracks_expiry', true)
        ->assertJsonPath('meta.tax_basis_points', 0)
        ->assertJsonMissing(['name' => 'Offline inactive product'])
        ->assertHeader('Cache-Control', 'no-cache, no-store, private');

    expect(array_keys($response->json('data.0')))->toBe([
        'id', 'name', 'sku', 'uom', 'identity_version', 'price', 'stock', 'tracks_stock', 'tracks_expiry',
        'stock_deliveries', 'warranty_days', 'updated_at',
    ])->and($response->json('data.0.stock_deliveries'))->toBe([[
        'id' => $delivery->id, 'received_on' => '2026-07-01', 'expires_on' => '2027-07-01',
        'lot_code' => 'SYNTHETIC-LOT', 'remaining_quantity' => 7, 'source' => 'restock',
    ]])->and($response->json('meta.version'))->toMatch('/\A[a-f0-9]{64}\z/')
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
    $payload = offlineSalePayload($operationId, $product, [
        'amount_paid' => '50.00',
        'discount' => '0.01',
        'quantity' => 2,
        'expected_unit_price' => '19.99',
    ]) + [
        'customer_name' => 'Luis Cruz',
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
        ->assertJsonPath('data.purchaser_name', 'Luis Cruz')
        ->assertJsonPath('data.payment_method', 'cash')
        ->assertJsonPath('data.subtotal', '39.98')
        ->assertJsonPath('data.discount_amount', '0.01')
        ->assertJsonPath('data.vat_amount', '0.00')
        ->assertJsonPath('data.total_amount', '39.97')
        ->assertJsonPath('data.amount_paid', '50.00')
        ->assertJsonPath('data.change_amount', '10.03')
        ->assertJsonPath('data.items.0.product_id', $product->id)
        ->assertJsonPath('data.items.0.unit_price', '19.99')
        ->assertJsonPath('data.items.0.quantity', 2);

    $saleId = $created->json('data.sale_id');

    initializeTestTenant($tenant);
    $product->fresh()->update(['price' => '25.00']);
    tenancy()->end();
    $tenant->sales_tax_basis_points = 0;
    $tenant->save();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertOk()
        ->assertJsonPath('data.sale_id', $saleId)
        ->assertJsonPath('data.replayed', true)
        ->assertJsonPath('data.total_amount', $created->json('data.total_amount'))
        ->assertJsonPath('data.change_amount', $created->json('data.change_amount'))
        ->assertJsonPath('data.items.0.unit_price', '19.99');

    initializeTestTenant($tenant);
    $sale = Sale::query()->findOrFail($saleId);

    expect(Sale::query()->count())->toBe(1)
        ->and(SaleItem::query()->count())->toBe(1)
        ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(1)
        ->and($product->fresh()->stock)->toBe(3)
        ->and($sale->cashier_id)->toBe($admin->id)
        ->and($sale->purchaser_name)->toBe('Luis Cruz')
        ->and($sale->client_operation_id)->toBe($operationId)
        ->and($sale->toArray())->not->toHaveKey('client_payload_hash');
});

test('offline percentage discounts replay and cannot be changed into fixed amounts', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('percent'), offlineDomain('percent'));
    initializeTestTenant($tenant);
    $product = Product::query()->create(offlineProductAttributes('Offline percentage product', ['price' => '19.99', 'stock' => 5]));
    tenancy()->end();
    $payload = offlineSalePayload((string) Str::uuid(), $product, [
        'quantity' => 2, 'amount_paid' => '50.00', 'discount' => '10.00', 'expected_unit_price' => '19.99',
    ]) + ['discount_type' => 'percent'];
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)->assertCreated()
        ->assertJsonPath('data.discount_amount', '4.00')
        ->assertJsonPath('data.total_amount', '35.98')
        ->assertJsonPath('data.change_amount', '14.02');
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)->assertOk()->assertJsonPath('data.replayed', true);
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, array_replace($payload, ['discount_type' => 'amount']))
        ->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, array_replace($payload, ['client_operation_id' => (string) Str::uuid(), 'discount' => '100.01']))
        ->assertUnprocessable()->assertJsonValidationErrors('discount');
    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(1)->and($product->fresh()->stock)->toBe(3);
});

test('an offline sale with a historical tax snapshot conflicts without ledger writes', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('tax-change'), offlineDomain('tax-change'));
    initializeTestTenant($tenant);
    $product = Product::query()->create(offlineProductAttributes('Tax change product', ['stock' => 2]));
    tenancy()->end();

    $tenant->sales_tax_basis_points = 0;
    $tenant->save();

    $operationId = (string) Str::uuid();
    $payload = offlineSalePayload($operationId, $product);
    $payload['expected_tax_basis_points'] = 1200;
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertConflict()
        ->assertJsonPath('code', 'sale_conflict')
        ->assertJsonFragment([
            'type' => 'tax_changed',
            'expected_tax_basis_points' => 1200,
            'current_tax_basis_points' => 0,
        ]);

    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(0)
        ->and(SaleItem::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(2);
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->getJson('http://'.$tenant->domains->first()->domain.'/sales/offline-catalog')
        ->assertOk()
        ->assertJsonPath('meta.tax_basis_points', 0);

    $payload['expected_tax_basis_points'] = 0;
    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertCreated()
        ->assertJsonPath('data.client_operation_id', $operationId)
        ->assertJsonPath('data.vat_amount', '0.00')
        ->assertJsonPath('data.total_amount', '10.00');

    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(1)
        ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(1)
        ->and($product->fresh()->stock)->toBe(1);
});

test('a historical operation stored with the earlier payload hash replays without a duplicate sale', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('legacy-hash'), offlineDomain('legacy-hash'));
    initializeTestTenant($tenant);
    $product = Product::query()->create(offlineProductAttributes('Legacy hash product', ['stock' => 2]));
    tenancy()->end();

    $operationId = (string) Str::uuid();
    $payload = offlineSalePayload($operationId, $product);
    $payload['expected_tax_basis_points'] = 1200;
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';

    $legacyPayload = [
        'cashier_id' => $admin->id,
        'payment_method' => 'cash',
        'amount_paid_cents' => 2000,
        'discount_cents' => 0,
        'items' => [[
            'product_id' => $product->id,
            'quantity' => 1,
            'expected_unit_price_cents' => 1000,
        ]],
    ];
    unset($payload['cart_items'][0]['expected_identity_version']);
    initializeTestTenant($tenant);
    $historical = Sale::query()->create([
        'cashier_id' => $admin->id,
        'subtotal' => '10.00',
        'discount_amount' => '0.00',
        'vat_amount' => '1.20',
        'total_amount' => '11.20',
        'amount_paid' => '20.00',
        'change_amount' => '8.80',
        'payment_method' => 'cash',
        'client_operation_id' => $operationId,
        'client_payload_hash' => hash('sha256', json_encode($legacyPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
    ]);
    tenancy()->end();
    $tenant->sales_tax_basis_points = 0;
    $tenant->save();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertOk()
        ->assertJsonPath('data.replayed', true)
        ->assertJsonPath('data.sale_id', $historical->id)
        ->assertJsonPath('data.vat_amount', '1.20');

    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(1)
        ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(2);
});

test('an offline stock conflict rolls back every product and can be retried under the same operation id', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('atomic'), offlineDomain('atomic'));
    initializeTestTenant($tenant);
    $available = Product::query()->create(offlineProductAttributes('Available offline product', ['stock' => 4]));
    $short = Product::query()->create(offlineProductAttributes('Short offline product', ['stock' => 0]));
    tenancy()->end();

    $operationId = (string) Str::uuid();
    $payload = offlineSalePayload($operationId, $available, ['amount_paid' => '30.00']);
    $payload['cart_items'][] = [
        'id' => $short->id,
        'expected_identity_version' => ProductSaleIdentity::version($short),
        'quantity' => 1,
        'expected_unit_price' => '10.00',
    ];
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertConflict()
        ->assertJsonPath('code', 'sale_conflict')
        ->assertJsonFragment([
            'type' => 'insufficient_stock',
            'product_id' => $short->id,
            'requested_quantity' => 1,
            'available_stock' => 0,
        ]);

    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(0)
        ->and(SaleItem::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)
        ->and($available->fresh()->stock)->toBe(4)
        ->and($short->fresh()->stock)->toBe(0);
    $short->fresh()->update(['stock' => 1]);
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertCreated()
        ->assertJsonPath('data.client_operation_id', $operationId)
        ->assertJsonPath('data.replayed', false);

    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(1)
        ->and(SaleItem::query()->count())->toBe(2)
        ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(2)
        ->and($available->fresh()->stock)->toBe(3)
        ->and($short->fresh()->stock)->toBe(0);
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
        ->postJson($url, offlineSalePayload($conflictedOperation, $product, [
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
    $acceptedPayload = offlineSalePayload($operationId, $product, [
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
    $payload = offlineSalePayload('not-a-uuid', $product, [
        'payment_method' => 'gcash',
        'expected_unit_price' => '10.001',
    ]);
    $payload['cart_items'][0]['name'] = 'Injected name';
    $payload['expected_tax_basis_points'] = 10001;

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'client_operation_id',
            'payment_method',
            'expected_tax_basis_points',
            'cart_items.0',
            'cart_items.0.expected_unit_price',
        ]);
});

test('shop admins and cashiers can sync their own sales while technicians cannot', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('roles'), offlineDomain('roles'));
    initializeTestTenant($tenant);
    $product = Product::query()->create(offlineProductAttributes('Offline role product', ['stock' => 3]));
    $cashier = User::query()->create([
        'name' => 'Offline Cashier',
        'email' => 'cashier@'.$tenant->domains->first()->domain,
        'password' => 'password',
        'role' => 'cashier',
        'is_active' => true,
    ]);
    $technician = User::query()->create([
        'name' => 'Offline Technician',
        'email' => 'technician@'.$tenant->domains->first()->domain,
        'password' => 'password',
        'role' => 'technician',
        'is_active' => true,
    ]);
    tenancy()->end();

    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';
    $adminOperationId = (string) Str::uuid();
    $cashierOperationId = (string) Str::uuid();
    $technicianOperationId = (string) Str::uuid();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, offlineSalePayload($adminOperationId, $product))
        ->assertCreated()
        ->assertJsonPath('data.cashier_id', $admin->id);

    $this->actingAs($cashier, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, offlineSalePayload($cashierOperationId, $product))
        ->assertCreated()
        ->assertJsonPath('data.cashier_id', $cashier->id);

    $this->actingAs($technician, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, offlineSalePayload($technicianOperationId, $product))
        ->assertForbidden();

    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(2)
        ->and(Sale::query()->where('client_operation_id', $technicianOperationId)->exists())->toBeFalse()
        ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(2)
        ->and($product->fresh()->stock)->toBe(1);
});

test('the same offline operation identifier remains isolated across three tenant databases', function (): void {
    [$tenantA, $adminA] = provisionTestTenant(offlineTenantId('isolation-a'), offlineDomain('isolation-a'));
    [$tenantB, $adminB] = provisionTestTenant(offlineTenantId('isolation-b'), offlineDomain('isolation-b'));
    [$tenantC, $adminC] = provisionTestTenant(offlineTenantId('isolation-c'), offlineDomain('isolation-c'));

    initializeTestTenant($tenantA);
    $productA = Product::query()->create(offlineProductAttributes('Tenant A offline product'));
    initializeTestTenant($tenantB);
    $productB = Product::query()->create(offlineProductAttributes('Tenant B offline product'));
    initializeTestTenant($tenantC);
    $productC = Product::query()->create(offlineProductAttributes('Tenant C offline product'));
    tenancy()->end();

    expect($productA->id)->toBe($productB->id)->toBe($productC->id);

    $operationId = (string) Str::uuid();
    $payload = offlineSalePayload($operationId, $productA);

    $this->actingAs($adminA, 'web')
        ->withSession(['tenant_context_id' => $tenantA->id])
        ->postJson('http://'.$tenantA->domains->first()->domain.'/sales/offline-sync', $payload)
        ->assertCreated()
        ->assertJsonPath('data.client_operation_id', $operationId);

    $this->actingAs($adminB, 'web')
        ->withSession(['tenant_context_id' => $tenantB->id])
        ->postJson('http://'.$tenantB->domains->first()->domain.'/sales/offline-sync', offlineSalePayload($operationId, $productB))
        ->assertCreated()
        ->assertJsonPath('data.client_operation_id', $operationId);

    $this->actingAs($adminC, 'web')
        ->withSession(['tenant_context_id' => $tenantC->id])
        ->postJson('http://'.$tenantC->domains->first()->domain.'/sales/offline-sync', offlineSalePayload($operationId, $productC))
        ->assertCreated()
        ->assertJsonPath('data.client_operation_id', $operationId);

    initializeTestTenant($tenantA);
    expect(Sale::query()->where('client_operation_id', $operationId)->count())->toBe(1)
        ->and(SaleItem::query()->count())->toBe(1)
        ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(1)
        ->and(Product::query()->findOrFail($productA->id)->stock)->toBe(2);

    initializeTestTenant($tenantB);
    expect(Sale::query()->where('client_operation_id', $operationId)->count())->toBe(1)
        ->and(SaleItem::query()->count())->toBe(1)
        ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(1)
        ->and(Product::query()->findOrFail($productB->id)->stock)->toBe(2);

    initializeTestTenant($tenantC);
    expect(Sale::query()->where('client_operation_id', $operationId)->count())->toBe(1)
        ->and(SaleItem::query()->count())->toBe(1)
        ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(1)
        ->and(Product::query()->findOrFail($productC->id)->stock)->toBe(2);
});

test('cash-only pilot rejects noncash at HTTP and action boundaries without changing historical sales', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('cash-only'), offlineDomain('cash-only'));
    initializeTestTenant($tenant);
    $product = Product::query()->create(offlineProductAttributes('Cash only product'));
    $historical = Sale::query()->create([
        'cashier_id' => $admin->id, 'subtotal' => '10.00', 'discount_amount' => '0.00',
        'vat_amount' => '0.00', 'total_amount' => '10.00', 'amount_paid' => '10.00',
        'change_amount' => '0.00', 'payment_method' => 'gcash',
    ]);
    $product->update(['price' => '20.00']);
    tenancy()->end();
    $tenant->sales_tax_basis_points = 0;
    $tenant->save();

    foreach (['gcash', 'card'] as $method) {
        $payload = ['payment_method' => $method, 'amount_paid' => '11.20',
            'cart_items' => [['id' => $product->id, 'quantity' => 1]]];
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->postJson('http://'.$tenant->domains->first()->domain.'/sales', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        initializeTestTenant($tenant);
        expect(fn () => app(RecordSaleAction::class)->execute($payload, $admin))
            ->toThrow(ValidationException::class);
        expect(Sale::query()->count())->toBe(1)
            ->and(Sale::query()->findOrFail($historical->id)->amount_paid)->toBe('10.00')
            ->and($product->fresh()->stock)->toBe(3)
            ->and(StockLog::query()->count())->toBe(0);
        tenancy()->end();
    }
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get('http://'.$tenant->domains->first()->domain.'/sales/create')->assertOk()
        ->assertDontSee('id="payment-gcash"', false)->assertDontSee('id="payment-card"', false)
        ->assertSee('Only cash payments are supported.');
});

test('offline product identity changes require review and unchanged retry preserves the original snapshot', function (string $field, string|int $replacement): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('identity-'.$field), offlineDomain('identity-'.str_replace('_', '-', $field)));
    initializeTestTenant($tenant);
    $product = Product::query()->create(offlineProductAttributes('Original printing item', ['stock' => 5]));
    $payload = offlineSalePayload((string) Str::uuid(), $product);
    $identity = ProductSaleIdentity::version($product);
    $original = $product->$field;
    $product->update([$field => $replacement]);
    tenancy()->end();
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)->assertConflict()
        ->assertJsonFragment(['type' => 'identity_changed', 'product_id' => $product->id]);
    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(0)->and(SaleItem::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)->and($product->fresh()->stock)->toBe(5);
    $product->update([$field => $original, 'stock' => 4]);
    expect(ProductSaleIdentity::version($product->fresh()))->toBe($identity);
    tenancy()->end();
    $created = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)->assertCreated()
        ->assertJsonPath('data.items.0.name', 'Original printing item')
        ->assertJsonPath('data.items.0.uom', 'piece')
        ->assertJsonPath('data.items.0.warranty_days', 0);
    initializeTestTenant($tenant);
    $product->update([$field => $replacement]);
    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)->assertOk()->assertJsonPath('data.replayed', true)
        ->assertJsonPath('data.sale_id', $created->json('data.sale_id'))
        ->assertJsonPath('data.items.0.name', 'Original printing item')
        ->assertJsonPath('data.items.0.uom', 'piece');
    $changed = $payload;
    $changed['cart_items'][0]['expected_identity_version'] = ProductSaleIdentity::version($product);
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $changed)->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
    unset($changed['cart_items'][0]['expected_identity_version']);
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $changed)->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(1)->and(StockLog::query()->count())->toBe(1)
        ->and($product->fresh()->stock)->toBe(3);
})->with(['name' => ['name', 'Renamed printing item'], 'unit' => ['uom', 'roll'], 'warranty' => ['warranty_days', 30]]);

test('legacy pending identities require reconciliation while accepted pre-identity operations still replay', function (): void {
    [$tenant, $admin] = provisionTestTenant(offlineTenantId('old-identity'), offlineDomain('old-identity'));
    initializeTestTenant($tenant);
    $product = Product::query()->create(offlineProductAttributes('Old identity product'));
    $payload = offlineSalePayload((string) Str::uuid(), $product);
    $payload['expected_tax_basis_points'] = 1200;
    $payload['occurred_at'] = now('UTC')->subDay()->format('Y-m-d\TH:i:s.v\Z');
    unset($payload['cart_items'][0]['expected_identity_version']);
    tenancy()->end();
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)->assertConflict()->assertJsonFragment(['type' => 'identity_unverified']);
    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(0)->and(StockLog::query()->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(3);
    // Model an already accepted pre-identity operation without asking the new writer to accept it.
    $canonical = ['cashier_id' => $admin->id, 'payment_method' => 'cash', 'amount_paid_cents' => 2000,
        'discount_cents' => 0, 'items' => [['product_id' => $product->id, 'quantity' => 1, 'expected_unit_price_cents' => 1000]],
        'expected_tax_basis_points' => 1200, 'occurred_at' => $payload['occurred_at']];
    $sale = Sale::query()->create([
        'cashier_id' => $admin->id, 'subtotal' => '10.00', 'discount_amount' => '0.00',
        'vat_amount' => '1.20', 'total_amount' => '11.20', 'amount_paid' => '20.00',
        'change_amount' => '8.80', 'payment_method' => 'cash', 'client_operation_id' => $payload['client_operation_id'],
        'client_payload_hash' => hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        'occurred_at' => CarbonImmutable::parse($payload['occurred_at']),
    ]);
    $product->update(['name' => 'Changed after acceptance', 'uom' => 'roll']);
    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.sale_id', $sale->id);
    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(1)->and(StockLog::query()->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(3);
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

function offlineSalePayload(string $operationId, Product $product, array $overrides = []): array
{
    return [
        'client_operation_id' => $operationId,
        'expected_tax_basis_points' => 0,
        'payment_method' => $overrides['payment_method'] ?? 'cash',
        'amount_paid' => $overrides['amount_paid'] ?? '20.00',
        'discount' => $overrides['discount'] ?? '0.00',
        'cart_items' => [[
            'id' => $product->id,
            'quantity' => $overrides['quantity'] ?? 1,
            'expected_unit_price' => $overrides['expected_unit_price'] ?? '10.00',
            'expected_identity_version' => ProductSaleIdentity::version($product),
        ]],
    ];
}

<?php

use App\Actions\Sales\ConvertQuotationAction;
use App\Actions\Sales\CreateQuotationAction;
use App\Actions\Sales\SyncOfflineSaleAction;
use App\Exceptions\Sales\OfflineSaleConflict;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockDeliveryMovement;
use App\Models\StockLog;
use App\Support\Sales\ProductSaleIdentity;
use App\ValueObjects\Sales\OfflineSaleContext;
use Illuminate\Support\Str;

function deliverySaleFixture(bool $expiry = false): array
{
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('delivery_sale_'.$suffix, 'delivery-sale-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $product = Product::create(['name' => 'Synthetic ink', 'sku' => 'INK', 'price' => '10.00',
        'stock' => 10, 'tracks_stock' => true, 'tracks_expiry' => $expiry, 'is_active' => true]);
    $first = $product->stockDeliveries()->create(['received_on' => '2026-07-01', 'expires_on' => $expiry ? '2026-11-07' : null,
        'initial_quantity' => 4, 'remaining_quantity' => 4, 'source' => 'restock']);
    $second = $product->stockDeliveries()->create(['received_on' => '2026-11-01', 'expires_on' => $expiry ? '2026-12-31' : null,
        'initial_quantity' => 6, 'remaining_quantity' => 6, 'source' => 'restock']);

    return [$tenant, $admin, $product, $first, $second];
}

function deliverySalePayload(Product $product, array $picks, string $occurredAt = '2026-11-07T15:59:00.000Z'): array
{
    return ['client_operation_id' => (string) Str::uuid(), 'occurred_at' => $occurredAt,
        'expected_tax_basis_points' => 0, 'payment_method' => 'cash', 'amount_paid' => '100.00',
        'cart_items' => [['id' => $product->id, 'quantity' => array_sum(array_column($picks, 'quantity')),
            'expected_unit_price' => '10.00', 'expected_identity_version' => ProductSaleIdentity::version($product),
            'delivery_allocations' => $picks]]];
}

test('a dated nonexpiring delivery requires the original offline checkout time', function (): void {
    [$tenant, $admin, $product, $first] = deliverySaleFixture();
    $payload = deliverySalePayload($product, [['delivery_id' => $first->id, 'quantity' => 1]]);
    unset($payload['occurred_at']);
    expect(fn () => app(SyncOfflineSaleAction::class)->execute($payload, $admin))->toThrow(OfflineSaleConflict::class);
    expect(Sale::count())->toBe(0)->and(StockLog::count())->toBe(0)
        ->and($first->fresh()->remaining_quantity)->toBe(4)->and((int) $product->fresh()->stock)->toBe(10);
});

test('offline sale consumes the selected multiple deliveries exactly once and rejects a changed replay', function (): void {
    [$tenant, $admin, $product, $first, $second] = deliverySaleFixture();
    $payload = deliverySalePayload($product, [['delivery_id' => $first->id, 'quantity' => 3], ['delivery_id' => $second->id, 'quantity' => 2]]);
    $sync = app(SyncOfflineSaleAction::class);
    $accepted = $sync->execute($payload, $admin);
    $replay = $sync->execute($payload, $admin);
    expect($replay->sale->id)->toBe($accepted->sale->id)
        ->and(Sale::count())->toBe(1)->and($product->fresh()->stock)->toBe(5)
        ->and($first->fresh()->remaining_quantity)->toBe(1)->and($second->fresh()->remaining_quantity)->toBe(4)
        ->and(StockLog::count())->toBe(1)->and(StockDeliveryMovement::count())->toBe(2);
    $payload['cart_items'][0]['delivery_allocations'] = [['delivery_id' => $second->id, 'quantity' => 5]];
    expect(fn () => $sync->execute($payload, $admin))->toThrow(OfflineSaleConflict::class);
    expect($product->fresh()->stock)->toBe(5)->and(Sale::count())->toBe(1);
});

test('a missing or exhausted selected delivery returns a typed conflict without any deductions', function (): void {
    [$tenant, $admin, $product, $first, $second] = deliverySaleFixture();
    tenancy()->end();
    $base = 'http://'.$tenant->domains->first()->domain;
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    foreach ([999999, $first->id] as $id) {
        $this->postJson($base.'/sales/offline-sync', deliverySalePayload($product, [['delivery_id' => $id, 'quantity' => 5]]))
            ->assertConflict()->assertJsonPath('code', 'sale_conflict')
            ->assertJsonFragment(['type' => 'delivery_allocation_conflict']);
    }
    initializeTestTenant($tenant);
    expect(Sale::count())->toBe(0)->and(StockLog::count())->toBe(0)->and(StockDeliveryMovement::count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(10)->and($first->fresh()->remaining_quantity)->toBe(4);
});

test('delayed sync uses the checkout day in Manila including its midnight expiry boundary', function (): void {
    [$tenant, $admin, $product, $first] = deliverySaleFixture(true);
    $this->travelTo(now('UTC')->setDate(2026, 11, 9));
    $sync = app(SyncOfflineSaleAction::class);
    $sync->execute(deliverySalePayload($product, [['delivery_id' => $first->id, 'quantity' => 1]]), $admin);
    expect($first->fresh()->remaining_quantity)->toBe(3);
    $afterMidnight = deliverySalePayload($product, [['delivery_id' => $first->id, 'quantity' => 1]], '2026-11-07T16:00:00.000Z');
    expect(fn () => $sync->execute($afterMidnight, $admin))->toThrow(OfflineSaleConflict::class);
    expect($product->fresh()->stock)->toBe(9)->and(Sale::count())->toBe(1);
    $this->travelBack();
});

test('expiry tracked unknown expiry and pending legacy no-pick sales require review', function (): void {
    [$tenant, $admin, $product, $first] = deliverySaleFixture(true);
    $first->update(['expires_on' => null]);
    $payload = deliverySalePayload($product, [['delivery_id' => $first->id, 'quantity' => 1]]);
    expect(fn () => app(SyncOfflineSaleAction::class)->execute($payload, $admin))->toThrow(OfflineSaleConflict::class);
    unset($payload['cart_items'][0]['delivery_allocations']);
    expect(fn () => app(SyncOfflineSaleAction::class)->execute($payload, $admin))->toThrow(OfflineSaleConflict::class);
    expect($product->fresh()->stock)->toBe(10)->and(Sale::count())->toBe(0)->and(StockLog::count())->toBe(0);
});

test('a delivery identifier from another tenant cannot consume this shops physical stock', function (): void {
    [$tenantA, $adminA, $productA, $firstA] = deliverySaleFixture();
    tenancy()->end();
    [$tenantB, $adminB, $productB, $firstB] = deliverySaleFixture();
    $foreign = $productB->stockDeliveries()->create(['received_on' => '2026-11-01', 'initial_quantity' => 1,
        'remaining_quantity' => 0, 'source' => 'restock']);
    tenancy()->end();
    initializeTestTenant($tenantA);
    $payload = deliverySalePayload($productA, [['delivery_id' => $foreign->id, 'quantity' => 1]]);
    expect(fn () => app(SyncOfflineSaleAction::class)->execute($payload, $adminA))->toThrow(OfflineSaleConflict::class);
    expect($productA->fresh()->stock)->toBe(10)->and($firstA->fresh()->remaining_quantity)->toBe(4)->and(Sale::count())->toBe(0);
    tenancy()->end();
    initializeTestTenant($tenantB);
    expect($productB->fresh()->stock)->toBe(10)->and($firstB->fresh()->remaining_quantity)->toBe(4)->and(Sale::count())->toBe(0);
});

test('accepted pre-delivery queue hashes replay unchanged after the product has multiple deliveries', function (): void {
    [$tenant, $admin, $product, $first] = deliverySaleFixture();
    $payload = deliverySalePayload($product, [['delivery_id' => $first->id, 'quantity' => 1]]);
    unset($payload['cart_items'][0]['delivery_allocations']);
    $canonical = ['cashier_id' => (int) $admin->id, 'payment_method' => 'cash', 'amount_paid_cents' => 10000,
        'discount_cents' => 0, 'items' => [['product_id' => (int) $product->id, 'quantity' => 1,
            'expected_unit_price_cents' => 1000, 'expected_identity_version' => ProductSaleIdentity::version($product)]],
        'expected_tax_basis_points' => 0, 'occurred_at' => $payload['occurred_at']];
    $sale = Sale::create([
        'cashier_id' => $admin->id, 'purchaser_name' => 'Walk-in', 'payment_method' => 'cash',
        'subtotal' => '10.00', 'discount_amount' => '0.00', 'vat_amount' => '0.00',
        'total_amount' => '10.00', 'amount_paid' => '100.00', 'change_amount' => '90.00',
        'client_operation_id' => $payload['client_operation_id'],
        'client_payload_hash' => hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        'occurred_at' => OfflineSaleContext::parseOccurredAt($payload['occurred_at']),
    ]);
    $sale->items()->create(['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1,
        'unit_price' => '10.00', 'line_total' => '10.00']);
    $result = app(SyncOfflineSaleAction::class)->execute($payload, $admin);
    expect($result->replayed)->toBeTrue()->and($result->sale->id)->toBe($sale->id)
        ->and($result->sale->items->sole()->quantity)->toBe(1)
        ->and($product->fresh()->stock)->toBe(10)->and($first->fresh()->remaining_quantity)->toBe(4)
        ->and(Sale::count())->toBe(1)->and(StockLog::count())->toBe(0)->and(StockDeliveryMovement::count())->toBe(0);
    $payload['cart_items'][0]['delivery_allocations'] = [['delivery_id' => $first->id, 'quantity' => 1]];
    expect(fn () => app(SyncOfflineSaleAction::class)->execute($payload, $admin))->toThrow(OfflineSaleConflict::class);
});

test('quotation conversion consumes actual multiple delivery picks and remains exactly once', function (): void {
    [$tenant, $admin, $product, $first, $second] = deliverySaleFixture();
    $quotation = app(CreateQuotationAction::class)->execute(['cart_items' => [['id' => $product->id, 'quantity' => 5]]], $admin);
    $conversion = ['amount_paid' => '100.00', 'delivery_allocations' => [$product->id => [
        ['delivery_id' => $first->id, 'quantity' => 3], ['delivery_id' => $second->id, 'quantity' => 2]]]];
    $sale = app(ConvertQuotationAction::class)->execute($quotation, $conversion, $admin);
    $repeat = app(ConvertQuotationAction::class)->execute($quotation, $conversion, $admin);
    expect($repeat->id)->toBe($sale->id)->and($first->fresh()->remaining_quantity)->toBe(1)
        ->and($second->fresh()->remaining_quantity)->toBe(4)->and($product->fresh()->stock)->toBe(5)
        ->and($quotation->fresh()->converted_sale_id)->toBe($sale->id)->and(Sale::count())->toBe(1);
});

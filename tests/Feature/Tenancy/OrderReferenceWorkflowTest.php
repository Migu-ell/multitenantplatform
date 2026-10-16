<?php

use App\Actions\Sales\RecordSaleAction;
use App\Actions\Sales\SyncOfflineSaleAction;
use App\Models\Product;
use App\Models\Sale;
use App\Support\Sales\ProductSaleIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

afterEach(function (): void {
    $this->travelBack();
});

function orderReferenceFixture(): array
{
    $id = 'order_ref_'.Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant($id, str_replace('_', '-', $id).'.test');
    initializeTestTenant($tenant);
    $product = Product::create([
        'sku' => 'REF-'.Str::upper(Str::random(6)),
        'name' => 'Synthetic reference item',
        'price' => '25.00', 'cost' => '10.00', 'stock' => 8,
        'low_stock_threshold' => 1, 'tracks_stock' => true,
        'is_active' => true, 'warranty_days' => 30,
    ]);

    return [$tenant, $admin, $product];
}

function orderReferenceSale(Product $product, $admin): Sale
{
    return app(RecordSaleAction::class)->execute([
        'payment_method' => 'cash', 'amount_paid' => '30.00',
        'customer_name' => 'Synthetic Order Buyer',
        'cart_items' => [['id' => $product->id, 'quantity' => 1]],
    ], $admin);
}

function orderReferenceOfflineSale(Product $product, $admin): array
{
    $operationId = (string) Str::uuid();
    $payload = [
        'client_operation_id' => $operationId,
        'expected_tax_basis_points' => 0,
        'payment_method' => 'cash',
        'amount_paid' => '30.00',
        'customer_name' => 'Offline Reference Buyer',
        'cart_items' => [[
            'id' => $product->id, 'quantity' => 1,
            'expected_unit_price' => '25.00',
            'expected_identity_version' => ProductSaleIdentity::version($product),
        ]],
    ];

    return [$payload, app(SyncOfflineSaleAction::class)->execute($payload, $admin)];
}

test('a sale reference is derived from immutable sale data and survives catalog archival', function (): void {
    [$tenant, $admin, $product] = orderReferenceFixture();
    $sale = orderReferenceSale($product, $admin);
    $before = DB::connection('tenant')->table('sales')->where('id', $sale->id)->first();
    $reference = $sale->order_reference;
    expect($reference)->toMatch('/\AORD-[0-9]{8}-[0-9A-Z]{6,13}\z/')
        ->and($sale->fresh()->order_reference)->toBe($reference);
    $product->update(['is_active' => false, 'name' => 'Archived catalog name']);
    expect($sale->fresh()->order_reference)->toBe($reference)
        ->and(DB::connection('tenant')->table('sales')->where('id', $sale->id)->first())->toEqual($before);
});

test('offline response includes the same order reference on creation and replay', function (): void {
    [$tenant, $admin, $product] = orderReferenceFixture();
    [$payload, $created] = orderReferenceOfflineSale($product, $admin);
    $sync = app(SyncOfflineSaleAction::class);
    $replayed = $sync->execute($payload, $admin);
    expect($created->replayed)->toBeFalse()
        ->and($replayed->replayed)->toBeTrue()
        ->and($created->responseData()['order_reference'])->toBe($created->sale->order_reference)
        ->and($replayed->responseData()['order_reference'])->toBe($created->responseData()['order_reference'])
        ->and(Sale::count())->toBe(1);
});

test('RMA finds exact copied reference, old receipt number and offline UUID but rejects a wrong date', function (): void {
    [$tenant, $admin, $product] = orderReferenceFixture();
    $sale = orderReferenceSale($product, $admin);
    $reference = $sale->order_reference;
    [$offlinePayload, $offlineResult] = orderReferenceOfflineSale($product, $admin);
    $offlineSale = $offlineResult->sale;
    $offlineReference = $offlineSale->order_reference;
    $base = 'http://'.$tenant->domains->first()->domain;
    tenancy()->end();

    foreach ([
        [$reference, $sale->id, $reference],
        ['# '.strtolower($reference), $sale->id, $reference],
        [(string) $sale->id, $sale->id, $reference],
        [$offlinePayload['client_operation_id'], $offlineSale->id, $offlineReference],
    ] as [$search, $matchingId, $matchingReference]) {
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get($base.'/rma?q='.rawurlencode($search))
            ->assertOk()->assertSeeText('Receipt #'.$matchingId)->assertSeeText($matchingReference);
    }
    $wrongDate = 'ORD-19990101-'.substr($reference, strrpos($reference, '-') + 1);
    foreach ([$wrongDate, 'ORD-20261009-'.str_repeat('Z', 100)] as $search) {
        $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
            ->get($base.'/rma?q='.rawurlencode($search))
            ->assertOk()->assertDontSeeText('Receipt #'.$sale->id);
    }
});

test('the same numeric sale ID in another tenant cannot reveal the source receipt by full reference', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-09 12:00:00', 'Asia/Manila'));
    [$sourceTenant, $sourceAdmin, $sourceProduct] = orderReferenceFixture();
    $sourceSale = orderReferenceSale($sourceProduct, $sourceAdmin);
    $sourceReference = $sourceSale->order_reference;
    tenancy()->end();

    $this->travelTo(CarbonImmutable::parse('2026-10-10 12:00:00', 'Asia/Manila'));
    [$otherTenant, $otherAdmin, $otherProduct] = orderReferenceFixture();
    $otherSale = orderReferenceSale($otherProduct, $otherAdmin);
    expect($otherSale->id)->toBe($sourceSale->id)
        ->and($otherSale->order_reference)->not->toBe($sourceReference);
    $otherBase = 'http://'.$otherTenant->domains->first()->domain;
    tenancy()->end();

    $this->actingAs($otherAdmin, 'web')->withSession(['tenant_context_id' => $otherTenant->id])
        ->get($otherBase.'/rma?q='.rawurlencode($sourceReference))
        ->assertOk()->assertDontSeeText('Receipt #'.$otherSale->id);
});

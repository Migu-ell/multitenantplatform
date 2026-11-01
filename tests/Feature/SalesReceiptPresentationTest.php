<?php

use App\Models\Sale;
use App\Models\SaleItem;
use Carbon\CarbonImmutable;

test('receipt identifies missing item and payment details without inventing transaction data', function (): void {
    $sale = (new Sale)->setConnection('central');
    $sale->forceFill([
        'id' => 12, 'purchaser_name' => 'Walk-in', 'subtotal' => '125.00',
        'discount_amount' => '0.00', 'labor_amount' => '0.00', 'vat_amount' => '0.00',
        'total_amount' => '125.00', 'amount_paid' => '125.00', 'change_amount' => '0.00',
        'payment_method' => null, 'occurred_at' => CarbonImmutable::parse('2026-10-01T08:00:00Z'),
    ]);
    $sale->setRelation('items', collect());
    $sale->setRelation('cashier', null);
    $attributes = $sale->getAttributes();
    $shop = (object) ['shop_name' => 'Test shop', 'business_address' => null, 'phone_number' => null, 'email' => null];

    $html = view('app.sales.receipt', compact('sale', 'shop'))->render();
    expect($html)->toContain('Item details were not recorded for this transaction.', 'Not recorded', '125.00')
        ->and($sale->getAttributes())->toBe($attributes)
        ->and($sale->items)->toHaveCount(0);
});

test('receipt continues to show saved item snapshots and known cash payment', function (): void {
    $sale = (new Sale)->setConnection('central');
    $sale->forceFill([
        'id' => 13, 'purchaser_name' => 'Walk-in', 'subtotal' => '16.00',
        'discount_amount' => '0.00', 'labor_amount' => '0.00', 'vat_amount' => '0.00',
        'total_amount' => '16.00', 'amount_paid' => '20.00', 'change_amount' => '4.00',
        'payment_method' => 'cash', 'occurred_at' => CarbonImmutable::parse('2026-10-31T04:00:00Z'),
    ]);
    $sale->setRelation('items', collect([new SaleItem([
        'name' => 'Saved Xerox name', 'uom' => 'piece', 'quantity' => 4,
        'unit_price' => '4.00', 'line_total' => '16.00',
    ])]));
    $sale->setRelation('cashier', null);
    $shop = (object) ['shop_name' => 'Test shop', 'business_address' => null, 'phone_number' => null, 'email' => null];

    $html = view('app.sales.receipt', compact('sale', 'shop'))->render();
    expect($html)->toContain('Saved Xerox name', 'Cash', '16.00', '20.00', '4.00')
        ->not->toContain('Item details were not recorded', 'Not recorded');
});

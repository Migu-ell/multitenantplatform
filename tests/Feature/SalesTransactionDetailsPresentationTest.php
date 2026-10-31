<?php

use App\Models\Sale;
use App\Models\SaleItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Blade;

function transactionDetailsPresentationSale(): Sale
{
    $sale = (new Sale)->setConnection('central');
    $sale->forceFill([
        'id' => 21, 'purchaser_name' => 'Sample customer', 'subtotal' => '450.00',
        'discount_amount' => '25.00', 'labor_amount' => '0.00', 'vat_amount' => '0.00',
        'total_amount' => '425.00', 'payment_method' => 'cash',
        'occurred_at' => CarbonImmutable::parse('2026-10-31T04:00:00Z'),
    ]);
    $sale->setRelation('customer', null);
    $sale->setRelation('items', collect([
        new SaleItem(['name' => 'Saved monitor <script>alert(1)</script>', 'uom' => 'piece', 'quantity' => 2, 'unit_price' => '200.00', 'line_total' => '400.00']),
        new SaleItem(['name' => 'Saved service', 'quantity' => 1, 'unit_price' => '50.00', 'line_total' => '50.00']),
    ]));

    return $sale;
}

test('transaction dialog shows escaped saved line items quantities prices and totals without writes', function (): void {
    $sale = transactionDetailsPresentationSale();
    $attributes = $sale->getAttributes();
    $html = Blade::render('<x-sales-transaction-details :sale="$sale" />', compact('sale'));
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);

    expect($html)->toContain('Saved monitor &lt;script&gt;alert(1)&lt;/script&gt;', 'Saved service', '200.00', '400.00', '50.00', '425.00', 'Discount', '25.00', 'Transaction Date', 'Product/Service')
        ->not->toContain('<script>alert(1)</script>', 'Products sold', 'Sold (Manila)')
        ->and($xpath->query('//section[@role="dialog" and @aria-labelledby="sale-details-21-title"]')->length)->toBe(1)
        ->and($xpath->query('//table/tbody/tr')->length)->toBe(2)
        ->and(trim($xpath->query('//table/tbody/tr[1]/td[2]')->item(0)->textContent))->toBe('2')
        ->and($xpath->query('//ul[@aria-label="Product/Service"]/li')->length)->toBe(2)
        ->and($sale->getAttributes())->toBe($attributes);
});

test('transaction dialog preserves unknown historical item and payment states and the receipt link', function (): void {
    $sale = transactionDetailsPresentationSale();
    $sale->payment_method = null;
    $sale->setRelation('items', collect());
    $html = Blade::render('<x-sales-transaction-details :sale="$sale" />', compact('sale'));
    expect($html)->toContain('Item details were not recorded for this transaction.', 'Not recorded', 'View receipt', route('app.sales.receipt', $sale))
        ->not->toContain('Saved monitor', '<tbody>');
});

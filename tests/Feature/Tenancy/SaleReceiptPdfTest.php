<?php

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function pdfReceiptFixture(string $customerName = 'Receipt Customer', string $itemName = 'Original sold item'): array
{
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('pdf_receipt_'.$suffix, 'pdf-receipt-'.$suffix.'.test');
    initializeTestTenant($tenant);

    $product = Product::query()->create([
        'sku' => 'PDF-001', 'name' => 'Original catalog name', 'uom' => 'piece',
        'price' => '25.50', 'cost' => '10.00', 'stock' => 12,
        'low_stock_threshold' => 1, 'is_active' => true, 'tracks_stock' => true,
    ]);
    $sale = Sale::query()->create([
        'cashier_id' => $admin->id, 'purchaser_name' => $customerName,
        'subtotal' => '51.00', 'discount_amount' => '1.00', 'labor_amount' => '3.25',
        'vat_amount' => '6.00', 'total_amount' => '59.25', 'amount_paid' => '60.00',
        'change_amount' => '0.75', 'payment_method' => 'cash',
        'occurred_at' => CarbonImmutable::parse('2026-10-20T23:45:00Z'),
    ]);
    SaleItem::query()->create([
        'sale_id' => $sale->id, 'product_id' => $product->id,
        'name' => $itemName, 'uom' => 'piece', 'quantity' => 2,
        'unit_price' => '25.50', 'line_total' => '51.00', 'warranty_days' => 0,
    ]);

    return [$tenant, $admin, $product, $sale];
}

test('receipt PDF is inline, private and based on persisted sale snapshots without ledger changes', function (): void {
    [$tenant, $admin, $product, $sale] = pdfReceiptFixture();
    $reference = $sale->order_reference;
    $saleSnapshot = $sale->only([
        'subtotal', 'discount_amount', 'labor_amount', 'vat_amount', 'total_amount',
        'amount_paid', 'change_amount', 'occurred_at',
    ]);
    $itemSnapshot = $sale->items()->firstOrFail()->only(['name', 'quantity', 'unit_price', 'line_total']);
    $product->update(['name' => 'Changed catalog name', 'price' => '99.99']);
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/'.$sale->id.'/receipt/pdf';
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    for ($read = 0; $read < 2; $read++) {
        $response = $this->get($url)->assertOk();
        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))->toBe('inline; filename="receipt-'.$reference.'.pdf"')
            ->and($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->getContent())->toStartWith('%PDF-');
    }

    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(1)
        ->and(SaleItem::query()->count())->toBe(1)
        ->and(StockLog::query()->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(12)
        ->and($sale->fresh()->only(array_keys($saleSnapshot)))->toEqual($saleSnapshot)
        ->and($sale->items()->firstOrFail()->only(array_keys($itemSnapshot)))->toEqual($itemSnapshot);
});

test('receipt PDF requires authentication, owner access and the current tenant', function (): void {
    [$tenant, $admin, , $sale] = pdfReceiptFixture();
    $cashier = User::query()->create([
        'name' => 'Other cashier', 'email' => 'other@pdf-receipt.test',
        'password' => 'password', 'role' => 'cashier', 'is_active' => true,
    ]);
    $technician = User::query()->create([
        'name' => 'Technician', 'email' => 'technician@pdf-receipt.test',
        'password' => 'password', 'role' => 'technician', 'is_active' => true,
    ]);
    $ownSale = Sale::query()->create([
        'cashier_id' => $cashier->id, 'subtotal' => '5.00', 'discount_amount' => '0.00',
        'labor_amount' => '0.00', 'vat_amount' => '0.00', 'total_amount' => '5.00',
        'amount_paid' => '5.00', 'change_amount' => '0.00', 'payment_method' => 'cash',
    ]);
    $domain = $tenant->domains->first()->domain;
    $url = 'http://'.$domain.'/sales/'.$sale->id.'/receipt/pdf';
    $ownUrl = 'http://'.$domain.'/sales/'.$ownSale->id.'/receipt/pdf';
    tenancy()->end();

    $this->get($url)->assertRedirect();
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertForbidden();
    $this->get($ownUrl)->assertOk();
    $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertForbidden();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertOk();

    $otherSuffix = Str::lower(Str::random(8));
    [$otherTenant, $otherAdmin] = provisionTestTenant('pdf_other_'.$otherSuffix, 'pdf-other-'.$otherSuffix.'.test');
    $otherUrl = 'http://'.$otherTenant->domains->first()->domain.'/sales/'.$sale->id.'/receipt/pdf';
    $this->actingAs($otherAdmin, 'web')->withSession(['tenant_context_id' => $otherTenant->id])
        ->get($otherUrl)->assertNotFound();
});

test('receipt PDF escapes customer supplied markup and includes no external document action', function (): void {
    $payload = '<img src="https://attacker.example/receipt.png"><script>alert(1)</script>';
    [$tenant, $admin, , $sale] = pdfReceiptFixture($payload, $payload);
    $html = view('app.sales.receipt-pdf', [
        'sale' => $sale->load(['items', 'cashier']),
        'shop' => $tenant,
    ])->render();
    expect($html)->toContain('&lt;img', '&lt;script&gt;')
        ->not->toContain('<img src="https://attacker.example', '<script>alert(1)</script>');

    $url = 'http://'.$tenant->domains->first()->domain.'/sales/'.$sale->id.'/receipt/pdf';
    tenancy()->end();
    $pdf = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertOk()->getContent();

    expect($pdf)->toStartWith('%PDF-')
        ->not->toContain('/URI', '/JavaScript', 'https://attacker.example');
});

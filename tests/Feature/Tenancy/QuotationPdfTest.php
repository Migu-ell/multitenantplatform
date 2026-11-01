<?php

use App\Actions\Sales\CreateQuotationAction;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Sale;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Support\Str;

function pdfQuotationFixture(string $customerName = 'PDF Quote Customer', string $itemName = 'Original quoted item'): array
{
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('pdf_quote_'.$suffix, 'pdf-quote-'.$suffix.'.test');
    initializeTestTenant($tenant);

    $product = Product::query()->create([
        'sku' => 'PDF-Q-001', 'name' => $itemName, 'uom' => 'piece',
        'price' => '25.50', 'cost' => '10.00', 'stock' => 12,
        'low_stock_threshold' => 1, 'is_active' => true, 'tracks_stock' => true,
    ]);
    $quotation = app(CreateQuotationAction::class)->execute([
        'cart_items' => [['id' => $product->id, 'quantity' => 2]],
        'customer_name' => $customerName,
        'labor' => '3.25',
        'discount' => '1.00',
    ], $admin);

    return [$tenant, $admin, $product, $quotation];
}

test('quotation PDF is inline, private and uses saved snapshots without conversion or stock changes', function (): void {
    [$tenant, $admin, $product, $quotation] = pdfQuotationFixture();
    $quoteSnapshot = $quotation->only([
        'quote_no', 'customer_name', 'subtotal', 'discount_amount', 'labor_amount',
        'vat_amount', 'total_amount', 'status', 'converted_sale_id',
    ]);
    $itemSnapshot = $quotation->items()->firstOrFail()->only(['name', 'quantity', 'unit_price', 'line_total']);
    $product->update(['name' => 'Changed catalog name', 'price' => '99.99']);
    $url = 'http://'.$tenant->domains->first()->domain.'/quotations/'.$quotation->id.'/pdf';
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    for ($read = 0; $read < 2; $read++) {
        $response = $this->get($url)->assertOk();
        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))->toBe('inline; filename="quote-'.$quotation->quote_no.'.pdf"')
            ->and($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
            ->and($response->headers->get('Pragma'))->toBe('no-cache')
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->getContent())->toStartWith('%PDF-');
    }

    initializeTestTenant($tenant);
    expect(Quotation::query()->count())->toBe(1)
        ->and(QuotationItem::query()->count())->toBe(1)
        ->and(Sale::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(12)
        ->and($quotation->fresh()->only(array_keys($quoteSnapshot)))->toEqual($quoteSnapshot)
        ->and($quotation->items()->firstOrFail()->only(array_keys($itemSnapshot)))->toEqual($itemSnapshot);
});

test('quotation PDF requires authentication and current-tenant cashier or shop-admin access', function (): void {
    [$tenant, $admin, , $quotation] = pdfQuotationFixture();
    $cashier = User::query()->create([
        'name' => 'Cashier', 'email' => 'cashier@pdf-quote.test',
        'password' => 'password', 'role' => 'cashier', 'is_active' => true,
    ]);
    $technician = User::query()->create([
        'name' => 'Technician', 'email' => 'technician@pdf-quote.test',
        'password' => 'password', 'role' => 'technician', 'is_active' => true,
    ]);
    $domain = $tenant->domains->first()->domain;
    $url = 'http://'.$domain.'/quotations/'.$quotation->id.'/pdf';
    tenancy()->end();

    $this->get($url)->assertRedirect();
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertOk();
    $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertForbidden();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertOk();

    $otherSuffix = Str::lower(Str::random(8));
    [$otherTenant, $otherAdmin] = provisionTestTenant('pdf_quote_other_'.$otherSuffix, 'pdf-quote-other-'.$otherSuffix.'.test');
    $otherUrl = 'http://'.$otherTenant->domains->first()->domain.'/quotations/'.$quotation->id.'/pdf';
    $this->actingAs($otherAdmin, 'web')->withSession(['tenant_context_id' => $otherTenant->id])
        ->get($otherUrl)->assertNotFound();
});

test('quotation PDF escapes supplied markup and cannot embed external resources or actions', function (): void {
    $payload = '<img src="https://attacker.example/quote.png"><script>alert(1)</script>';
    [$tenant, $admin, , $quotation] = pdfQuotationFixture($payload, $payload);
    $html = view('app.quotations.pdf', [
        'quotation' => $quotation->load(['items', 'convertedSale']),
        'shop' => $tenant,
    ])->render();
    expect($html)->toContain('&lt;img', '&lt;script&gt;')
        ->not->toContain('<img src="https://attacker.example', '<script>alert(1)</script>');

    $url = 'http://'.$tenant->domains->first()->domain.'/quotations/'.$quotation->id.'/pdf';
    tenancy()->end();
    $pdf = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertOk()->getContent();

    expect($pdf)->toStartWith('%PDF-')
        ->not->toContain('/URI', '/JavaScript', 'https://attacker.example');
});

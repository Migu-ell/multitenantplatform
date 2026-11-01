<?php

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function receiptFixture(): array
{
    $id = 'receipt_'.Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant($id, str_replace('_', '-', $id).'.test');
    initializeTestTenant($tenant);

    $product = Product::query()->create([
        'sku' => 'receipt-001', 'name' => 'Original item', 'uom' => 'piece',
        'price' => '25.50', 'cost' => '10.00', 'stock' => 12,
        'low_stock_threshold' => 1, 'is_active' => true, 'tracks_stock' => true,
    ]);
    $sale = Sale::query()->create([
        'cashier_id' => $admin->id, 'purchaser_name' => 'Receipt Customer',
        'subtotal' => '51.00', 'discount_amount' => '1.00', 'labor_amount' => '3.25',
        'vat_amount' => '6.00', 'total_amount' => '59.25', 'amount_paid' => '60.00',
        'change_amount' => '0.75', 'payment_method' => 'cash',
        'occurred_at' => CarbonImmutable::parse('2026-10-20T23:45:00Z'),
    ]);
    SaleItem::query()->create([
        'sale_id' => $sale->id, 'product_id' => $product->id,
        'name' => 'Original item', 'uom' => 'piece', 'quantity' => 2,
        'unit_price' => '25.50', 'line_total' => '51.00', 'warranty_days' => 0,
    ]);

    return [$tenant, $admin, $product, $sale];
}

test('receipt renders historical sale snapshots and repeated reads do not change stock or ledgers', function (): void {
    [$tenant, $admin, $product, $sale] = receiptFixture();
    $reference = $sale->order_reference;
    $product->update(['name' => 'Current catalog name', 'price' => '99.99']);
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/'.$sale->id.'/receipt';
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id]);
    for ($read = 0; $read < 2; $read++) {
        $this->get($url)->assertOk()
            ->assertSee('Preview / print PDF')
            ->assertSee('target="_blank"', false)
            ->assertDontSee('window.print()', false)
            ->assertSee($reference)
            ->assertSee('Original item')->assertDontSee('Current catalog name')
            ->assertSee('₱25.50')->assertDontSee('₱99.99')
            ->assertSee('Receipt Customer')->assertSee('Oct 21, 2026 7:45 AM')
            ->assertSee('Labor charge')->assertSee('Historical tax')
            ->assertSee('₱59.25')->assertSee('₱60.00')->assertSee('₱0.75');
    }

    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(1)
        ->and(SaleItem::query()->count())->toBe(1)
        ->and(StockLog::query()->count())->toBe(0)
        ->and($product->fresh()->stock)->toBe(12);
});

test('receipt route enforces sale ownership and tenant boundaries', function (): void {
    [$tenant, $admin, , $sale] = receiptFixture();
    $cashier = User::query()->create([
        'name' => 'Other cashier', 'email' => 'other@receipt.test', 'password' => 'password',
        'role' => 'cashier', 'is_active' => true,
    ]);
    $technician = User::query()->create([
        'name' => 'Technician', 'email' => 'technician@receipt.test', 'password' => 'password',
        'role' => 'technician', 'is_active' => true,
    ]);
    $ownSale = Sale::query()->create([
        'cashier_id' => $cashier->id, 'subtotal' => '5.00', 'discount_amount' => '0.00',
        'labor_amount' => '0.00', 'vat_amount' => '0.00', 'total_amount' => '5.00',
        'amount_paid' => '5.00', 'change_amount' => '0.00', 'payment_method' => 'cash',
    ]);
    SaleItem::query()->create([
        'sale_id' => $ownSale->id, 'name' => 'Cashier item', 'uom' => 'piece',
        'quantity' => 1, 'unit_price' => '5.00', 'line_total' => '5.00', 'warranty_days' => 0,
    ]);
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/'.$sale->id.'/receipt';
    $ownUrl = 'http://'.$tenant->domains->first()->domain.'/sales/'.$ownSale->id.'/receipt';
    tenancy()->end();

    $this->get($url)->assertRedirect();
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertForbidden();
    $this->get($ownUrl)->assertOk()->assertSee('Cashier item');
    $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertForbidden();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertOk();

    $otherId = 'receipt_other_'.Str::lower(Str::random(8));
    [$otherTenant, $otherAdmin] = provisionTestTenant($otherId, str_replace('_', '-', $otherId).'.test');
    $otherUrl = 'http://'.$otherTenant->domains->first()->domain.'/sales/'.$sale->id.'/receipt';
    $this->actingAs($otherAdmin, 'web')->withSession(['tenant_context_id' => $otherTenant->id])
        ->get($otherUrl)->assertNotFound();
});

<?php

use App\Actions\Sales\RecordSaleAction;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Support\Str;

test('transaction dialogs respect sales visibility and viewing never changes stock or ledgers', function (): void {
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('sale_details_'.$suffix, 'sale-details-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $cashier = User::create(['name' => 'Cashier', 'email' => 'cashier@details.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $other = User::create(['name' => 'Other cashier', 'email' => 'other@details.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $technician = User::create(['name' => 'Technician', 'email' => 'tech@details.test', 'password' => 'password', 'role' => 'technician', 'is_active' => true]);
    $product = Product::create([
        'sku' => 'DETAILS-001', 'name' => 'Original sold product', 'price' => '25.50',
        'cost' => '10.00', 'stock' => 5, 'low_stock_threshold' => 1, 'is_active' => true, 'tracks_stock' => true,
    ]);
    $payload = ['payment_method' => 'cash', 'amount_paid' => '100.00', 'cart_items' => [['id' => $product->id, 'quantity' => 2]]];
    $ownSale = app(RecordSaleAction::class)->execute($payload, $cashier);
    $otherSale = app(RecordSaleAction::class)->execute($payload, $other);
    $product->update(['name' => 'Updated catalog product', 'price' => '99.99']);
    $url = 'http://'.$tenant->domains->first()->domain.'/sales';
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertOk()
        ->assertSee('modal-sale-details-'.$ownSale->id, false)
        ->assertSee('modal-sale-details-'.$otherSale->id, false)
        ->assertSee('Original sold product')->assertDontSee('Updated catalog product')
        ->assertSee('25.50')->assertSee('51.00')
        ->assertDontSee('<th>Receipt</th>', false)->assertSee('View receipt')
        ->assertSee('aria-haspopup="dialog"', false);

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertOk()
        ->assertSee('modal-sale-details-'.$ownSale->id, false)
        ->assertDontSee('modal-sale-details-'.$otherSale->id, false)
        ->assertDontSee('<th>Receipt</th>', false)->assertSee('View receipt');
    $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($url)->assertForbidden();

    initializeTestTenant($tenant);
    expect((int) $product->fresh()->stock)->toBe(1)
        ->and(Sale::count())->toBe(2)
        ->and(SaleItem::count())->toBe(2)
        ->and(StockLog::where('action_type', 'sale')->count())->toBe(2);
});

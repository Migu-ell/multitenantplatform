<?php

use App\Actions\Sales\RecordSaleAction;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;

uses(DatabaseMigrations::class);

test('archiving a product and deactivating staff preserve the complete sale ledger', function (): void {
    $tenantId = 'ledger_'.Str::lower(Str::random(8));
    $domain = 'ledger-'.Str::lower(Str::random(8)).'.test';
    [$tenant, $admin] = provisionTestTenant($tenantId, $domain);
    initializeTestTenant($tenant);

    $cashier = User::query()->create([
        'name' => 'Ledger Cashier',
        'email' => 'cashier@'.$domain,
        'password' => 'password',
        'role' => 'cashier',
        'is_active' => true,
    ]);
    $product = Product::query()->create([
        'category_id' => null,
        'sku' => 'ledger-'.Str::lower(Str::random(6)),
        'name' => 'Historical product snapshot',
        'price' => '25.00',
        'cost' => '10.00',
        'stock' => 4,
        'low_stock_threshold' => 1,
        'uom' => 'piece',
        'alt_uom' => null,
        'alt_factor' => 1,
        'alt_price' => null,
        'is_active' => true,
    ]);

    $sale = app(RecordSaleAction::class)->execute([
        'payment_method' => 'cash',
        'amount_paid' => '100.00',
        'discount' => '0.00',
        'cart_items' => [['id' => $product->id, 'quantity' => 2]],
    ], $cashier);
    $saleId = $sale->id;
    $cashierId = $cashier->id;
    $productId = $product->id;
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->delete("http://{$domain}/products/{$productId}")
        ->assertRedirect('/products');

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->delete("http://{$domain}/staff/{$cashierId}")
        ->assertRedirect('/staff');

    initializeTestTenant($tenant);

    $preservedSale = Sale::query()->findOrFail($saleId);
    $preservedItem = SaleItem::query()->where('sale_id', $saleId)->sole();
    $preservedLog = StockLog::query()->where('note', 'Sale #'.$saleId)->sole();

    expect((bool) Product::query()->findOrFail($productId)->is_active)->toBeFalse()
        ->and((bool) User::query()->findOrFail($cashierId)->is_active)->toBeFalse()
        ->and($preservedSale->cashier_id)->toBe($cashierId)
        ->and($preservedItem->product_id)->toBe($productId)
        ->and($preservedItem->name)->toBe('Historical product snapshot')
        ->and($preservedItem->quantity)->toBe(2)
        ->and($preservedItem->unit_price)->toBe('25.00')
        ->and($preservedLog->action_by)->toBe($cashierId)
        ->and($preservedLog->product_id)->toBe($productId)
        ->and($preservedLog->old_stock)->toBe(4)
        ->and($preservedLog->new_stock)->toBe(2);

    expect(fn () => $preservedSale->update(['discount_amount' => '1.00']))
        ->toThrow(LogicException::class, 'Ledger records cannot be updated.')
        ->and(fn () => $preservedItem->delete())
        ->toThrow(LogicException::class, 'Ledger records cannot be deleted.')
        ->and(fn () => $preservedLog->delete())
        ->toThrow(LogicException::class, 'Ledger records cannot be deleted.');

    expect(Sale::query()->count())->toBe(1)
        ->and(SaleItem::query()->count())->toBe(1)
        ->and(StockLog::query()->count())->toBe(1);
});

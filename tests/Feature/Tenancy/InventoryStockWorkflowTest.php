<?php

use App\Actions\Inventory\MoveProductStockAction;
use App\Actions\Sales\RecordSaleAction;
use App\Models\Product;
use App\Models\StockLog;
use App\Models\User;
use App\Support\Sales\ProductSaleIdentity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

function stockWorkflowProduct(array $overrides = []): Product
{
    return Product::create(array_merge([
        'name' => 'Synthetic physical item', 'sku' => 'SYNTHETIC-STOCK',
        'price' => '10.00', 'cost' => '5.00', 'stock' => 5,
        'low_stock_threshold' => 2, 'uom' => 'pcs', 'is_active' => true,
    ], $overrides));
}

beforeEach(function (): void {
    [$this->inventoryTenant, $this->inventoryAdmin] = provisionTestTenant('inventory-stock-workflow', 'inventory-stock-workflow.test');
    initializeTestTenant($this->inventoryTenant);
});

test('restock records actor count delta and reason and rejects a stale repeat', function (): void {
    $product = stockWorkflowProduct();
    $data = ['movement_type' => 'restock', 'quantity' => 3, 'expected_stock' => 5, 'reason' => 'Synthetic delivery reference', 'received_on' => now('Asia/Manila')->toDateString()];
    $log = app(MoveProductStockAction::class)->execute($product, $data, $this->inventoryAdmin);
    expect((int) $product->fresh()->stock)->toBe(8)
        ->and((int) $log->old_stock)->toBe(5)->and((int) $log->new_stock)->toBe(8)
        ->and((int) $log->qty_changed)->toBe(3)->and((int) $log->action_by)->toBe($this->inventoryAdmin->id)
        ->and($log->note)->toBe('Synthetic delivery reference');
    expect(fn () => app(MoveProductStockAction::class)->execute($product, $data, $this->inventoryAdmin))->toThrow(ValidationException::class);
    expect(StockLog::count())->toBe(1)->and((int) $product->fresh()->stock)->toBe(8);
});

test('count correction records an exact verified count and negative delta', function (): void {
    $product = stockWorkflowProduct();
    $log = app(MoveProductStockAction::class)->execute($product, ['movement_type' => 'count_correction', 'quantity' => 0, 'expected_stock' => 5, 'reason' => 'Verified synthetic count'], $this->inventoryAdmin);
    expect((int) $product->fresh()->stock)->toBe(0)->and((int) $log->qty_changed)->toBe(-5)->and($log->action_type)->toBe('manual_adjustment');
});

test('cashier cannot mutate inventory through the stock action', function (): void {
    $cashier = User::create(['name' => 'Synthetic cashier', 'email' => 'stock-cashier@test.invalid', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);
    $product = stockWorkflowProduct();
    expect(fn () => app(MoveProductStockAction::class)->execute($product, ['movement_type' => 'restock', 'quantity' => 1, 'expected_stock' => 5, 'reason' => 'Unauthorized'], $cashier))->toThrow(AuthorizationException::class);
    expect((int) $product->fresh()->stock)->toBe(5)->and(StockLog::count())->toBe(0);
});

test('service sells quantities without changing stock or adding a stock ledger movement', function (): void {
    $product = stockWorkflowProduct(['tracks_stock' => false, 'stock' => 0]);
    $sale = app(RecordSaleAction::class)->execute(['payment_method' => 'cash', 'amount_paid' => '100.00', 'discount' => '0.00', 'cart_items' => [['id' => $product->id, 'quantity' => 3]]], $this->inventoryAdmin);
    expect((int) $product->fresh()->stock)->toBe(0)->and(StockLog::count())->toBe(0)->and((int) $sale->items()->first()->quantity)->toBe(3)->and($product->isLowStock())->toBeFalse();
    expect(fn () => app(MoveProductStockAction::class)->execute($product, ['movement_type' => 'restock', 'quantity' => 1, 'expected_stock' => 0, 'reason' => 'Invalid service stock'], $this->inventoryAdmin))->toThrow(ValidationException::class);
});

test('stock mode changes identity while tracked mode retains original compatibility', function (): void {
    $product = stockWorkflowProduct();
    $old = 'v1:'.hash('sha256', json_encode(['id' => (int) $product->id, 'name' => (string) $product->name, 'uom' => $product->uom], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    expect(ProductSaleIdentity::version($product))->toBe($old);
    $product->tracks_stock = false;
    expect(ProductSaleIdentity::version($product))->not->toBe($old);
});

test('product update rejects stock edits and requires zero before switching mode', function (): void {
    $product = stockWorkflowProduct();
    $url = 'http://'.$this->inventoryTenant->domains->first()->domain.'/products/'.$product->id;
    $data = ['name' => $product->name, 'price' => '10.00', 'low_stock_threshold' => 2, 'tracks_stock' => 0];
    tenancy()->end();
    $this->actingAs($this->inventoryAdmin)->withSession(['tenant_context_id' => $this->inventoryTenant->id])->put($url, $data)->assertSessionHasErrors('tracks_stock');
    $this->actingAs($this->inventoryAdmin)->withSession(['tenant_context_id' => $this->inventoryTenant->id])->put($url, array_merge($data, ['stock' => 100]))->assertSessionHasErrors('stock');
    initializeTestTenant($this->inventoryTenant);
    expect((int) $product->fresh()->stock)->toBe(5)->and($product->fresh()->tracks_stock)->toBeTrue();
});

test('stock route rejects missing reason and negative count without ledger writes', function (): void {
    $product = stockWorkflowProduct();
    $url = 'http://'.$this->inventoryTenant->domains->first()->domain.'/products/'.$product->id.'/stock';
    tenancy()->end();
    $this->actingAs($this->inventoryAdmin)->withSession(['tenant_context_id' => $this->inventoryTenant->id])->post($url, ['movement_type' => 'count_correction', 'quantity' => -1, 'expected_stock' => 5, 'reason' => '   '])->assertSessionHasErrors(['quantity', 'reason']);
    initializeTestTenant($this->inventoryTenant);
    expect((int) $product->fresh()->stock)->toBe(5)->and(StockLog::count())->toBe(0);
});

test('service creation requires zero opening stock and persists explicit stock mode', function (): void {
    $url = 'http://'.$this->inventoryTenant->domains->first()->domain.'/products';
    $data = ['name' => 'Synthetic fixed-price printing', 'price' => '5.00', 'stock' => 1, 'low_stock_threshold' => 0, 'tracks_stock' => 0];
    tenancy()->end();
    $this->actingAs($this->inventoryAdmin)->withSession(['tenant_context_id' => $this->inventoryTenant->id])->post($url, $data)->assertSessionHasErrors('stock');
    $data['stock'] = 0;
    $this->actingAs($this->inventoryAdmin)->withSession(['tenant_context_id' => $this->inventoryTenant->id])->post($url, $data)->assertSessionHasNoErrors()->assertRedirect();
    initializeTestTenant($this->inventoryTenant);
    expect(Product::firstOrFail()->tracks_stock)->toBeFalse()->and(StockLog::count())->toBe(0);
});

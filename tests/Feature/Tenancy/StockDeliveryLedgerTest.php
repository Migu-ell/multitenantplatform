<?php

use App\Actions\Inventory\DeliveryLedger;
use App\Actions\Inventory\MoveProductStockAction;
use App\Models\Product;
use App\Models\StockDelivery;
use App\Models\StockDeliveryMovement;
use App\Models\StockLog;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function deliveryFixture(): array
{
    $suffix = Str::lower(Str::random(8));
    [$tenant, $actor] = provisionTestTenant('delivery_'.$suffix, 'delivery-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $product = Product::create(['name' => 'Synthetic delivery product', 'price' => 20, 'stock' => 10, 'tracks_stock' => true, 'is_active' => true]);

    return [$tenant, $actor, $product];
}

test('tenant delivery migration preserves opening stock as unknown and protects live movement rollback', function (): void {
    [$tenant, $actor, $product] = deliveryFixture();
    $migration = require database_path('migrations/tenant/2026_11_08_000001_add_stock_delivery_ledger_to_tenant_inventory.php');
    $previousDefault = DB::getDefaultConnection();
    $connectionName = 'tenant_migration';
    $configKey = 'database.connections.'.$connectionName;
    $original = config($configKey);
    $connection = $original;
    unset($connection['url']);
    $connection['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);
    DB::purge($connectionName);
    config()->set($configKey, $connection);
    DB::setDefaultConnection($connectionName);
    try {
        $migration->down();
        $migration->up();
        $opening = StockDelivery::where('product_id', $product->id)->firstOrFail();
        expect($opening->remaining_quantity)->toBe(10)->and($opening->received_on)->toBeNull()->and($opening->expires_on)->toBeNull()
            ->and((int) $product->fresh()->stock)->toBe(10)->and(StockLog::count())->toBe(0);
        $opening->update(['verified_by' => $actor->id]);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class);
        $opening->update(['verified_by' => null, 'clearance_review' => true]);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class);
        $opening->update(['clearance_review' => false]);
        app(MoveProductStockAction::class)->execute($product->fresh(), ['movement_type' => 'restock', 'quantity' => 1, 'expected_stock' => 10, 'reason' => 'Guarded rollback receipt', 'received_on' => now('Asia/Manila')->toDateString()], $actor);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class);
        expect(StockDeliveryMovement::count())->toBe(1)->and((int) $product->fresh()->stock)->toBe(11);
    } finally {
        DB::setDefaultConnection($previousDefault);
        DB::purge($connectionName);
        config()->set($configKey, $original);
    }
    tenancy()->end();
});

test('receiving retains unknown opening and two separately dated deliveries with attributed movement', function (): void {
    [, $actor, $product] = deliveryFixture();
    $action = app(MoveProductStockAction::class);
    $action->execute($product, ['movement_type' => 'restock', 'quantity' => 5, 'expected_stock' => 10, 'reason' => 'First physical delivery', 'received_on' => now('Asia/Manila')->subDays(5)->toDateString()], $actor);
    $action->execute($product, ['movement_type' => 'restock', 'quantity' => 7, 'expected_stock' => 15, 'reason' => 'Second physical delivery', 'received_on' => now('Asia/Manila')->toDateString()], $actor);
    $rows = $product->stockDeliveries()->orderBy('id')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows[0]->source)->toBe('legacy_opening')->and($rows[0]->received_on)->toBeNull()
        ->and($rows->pluck('remaining_quantity')->all())->toBe([10, 5, 7])
        ->and((int) StockDeliveryMovement::sum('quantity'))->toBe(12)
        ->and((int) $product->fresh()->stock)->toBe(22);
    tenancy()->end();
});

test('delivery picking consumes exact rows and stale picks roll back aggregate and immutable history', function (): void {
    [, $actor, $product] = deliveryFixture();
    $move = app(MoveProductStockAction::class);
    $move->execute($product, ['movement_type' => 'restock', 'quantity' => 5, 'expected_stock' => 10, 'reason' => 'New batch delivery', 'received_on' => now('Asia/Manila')->toDateString()], $actor);
    $delivery = $product->stockDeliveries()->where('source', 'restock')->firstOrFail();
    $correct = ['movement_type' => 'count_correction', 'quantity' => 11, 'expected_stock' => 15, 'reason' => 'Physical units damaged', 'delivery_allocations' => [['delivery_id' => $delivery->id, 'quantity' => 4]]];
    $move->execute($product, $correct, $actor);
    expect($delivery->fresh()->remaining_quantity)->toBe(1)->and((int) $product->fresh()->stock)->toBe(11);
    $before = StockLog::count();
    expect(fn () => $move->execute($product, [...$correct, 'expected_stock' => 11, 'quantity' => 7], $actor))->toThrow(ValidationException::class);
    expect((int) $product->fresh()->stock)->toBe(11)->and($delivery->fresh()->remaining_quantity)->toBe(1)->and(StockLog::count())->toBe($before);
    app(DeliveryLedger::class)->assertBalanced($product->fresh());
    tenancy()->end();
});

test('expiry holds reject sale consumption but physical corrections can remove held units', function (): void {
    [, $actor, $product] = deliveryFixture();
    $product->update(['tracks_expiry' => true]);
    app(MoveProductStockAction::class)->execute($product, ['movement_type' => 'restock', 'quantity' => 2, 'expected_stock' => 10, 'reason' => 'Label awaiting verification', 'received_on' => now('Asia/Manila')->toDateString()], $actor);
    $held = $product->stockDeliveries()->where('source', 'restock')->firstOrFail();
    expect(fn () => DB::connection('tenant')->transaction(function () use ($actor, $product, $held): void {
        $locked = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
        $locked->update(['stock' => 11]);
        $log = StockLog::create(['product_id' => $locked->id, 'action_by' => $actor->id, 'old_stock' => 12, 'new_stock' => 11, 'qty_changed' => -1, 'action_type' => 'sale', 'note' => 'Synthetic sale']);
        app(DeliveryLedger::class)->consume($locked, $log, [['delivery_id' => $held->id, 'quantity' => 1]], now());
    }))->toThrow(ValidationException::class);
    expect((int) $product->fresh()->stock)->toBe(12)->and($held->fresh()->remaining_quantity)->toBe(2);
    app(MoveProductStockAction::class)->execute($product, ['movement_type' => 'count_correction', 'quantity' => 10, 'expected_stock' => 12, 'reason' => 'Held stock physically discarded', 'delivery_allocations' => [['delivery_id' => $held->id, 'quantity' => 2]]], $actor);
    expect($held->fresh()->remaining_quantity)->toBe(0);
    tenancy()->end();
});

test('ledger refuses silent legacy reconciliation after delivery records already exist', function (): void {
    [, $actor, $product] = deliveryFixture();
    DB::connection('tenant')->transaction(fn () => app(DeliveryLedger::class)->ensureOpening($product));
    $product->update(['stock' => 50]);
    expect(fn () => app(MoveProductStockAction::class)->execute($product, ['movement_type' => 'restock', 'quantity' => 1, 'expected_stock' => 50, 'reason' => 'Mismatch must stay visible', 'received_on' => now('Asia/Manila')->toDateString()], $actor))->toThrow(ValidationException::class);
    expect(StockDelivery::count())->toBe(1)->and(StockDeliveryMovement::count())->toBe(0)->and((int) $product->fresh()->stock)->toBe(50);
    tenancy()->end();
});

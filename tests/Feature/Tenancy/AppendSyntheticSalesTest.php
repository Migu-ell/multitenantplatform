<?php

use App\Actions\Sales\RecordSaleAction;
use App\Actions\Testing\AppendSyntheticSales;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Support\Sales\TenantSalesTax;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function syntheticSalesProfile($tenant, $actor, array $changes = []): array
{
    return array_replace([
        'version' => 1,
        'tenant_id' => (string) $tenant->id,
        'batch' => 'eval-test-a',
        'sales' => 20,
        'product_count' => 12,
        'history_days' => 56,
        'end_date' => CarbonImmutable::now('Asia/Manila')->subDay()->toDateString(),
        'actor_id' => (int) $actor->id,
        'tax_basis_points' => app(TenantSalesTax::class)->currentBasisPoints(),
    ], $changes);
}

test('synthetic append preserves populated original rows and reconciles its own stock', function (): void {
    [$tenant, $actor] = provisionTestTenant('synthetic-'.Str::lower(Str::random(9)), 'synthetic-'.Str::lower(Str::random(9)).'.test');
    initializeTestTenant($tenant);
    $original = Product::query()->create([
        'sku' => 'ORIGINAL-1', 'name' => 'Original item', 'uom' => 'piece',
        'price' => '20.00', 'stock' => 25, 'tracks_stock' => true, 'is_active' => true,
    ]);
    $originalSale = app(RecordSaleAction::class)->execute([
        'payment_method' => 'cash', 'amount_paid' => '20.00', 'discount' => '0.00',
        'cart_items' => [['id' => $original->id, 'quantity' => 1]],
    ], $actor);
    $originalCount = Sale::query()->count();
    $originalStock = (int) $original->fresh()->stock;
    $profile = syntheticSalesProfile($tenant, $actor);

    $result = app(AppendSyntheticSales::class)->execute($actor, $profile);

    expect($result['products'])->toBe(12)
        ->and($result['sales'])->toBe(20)
        ->and($result['created_this_run'])->toBe(20)
        ->and($result['sale_lines'])->toBeGreaterThan(20)
        ->and(Sale::query()->count())->toBe($originalCount + 20)
        ->and($original->fresh()->stock)->toBe($originalStock)
        ->and($originalSale->fresh()->total_amount)->toBe('20.00')
        ->and(SaleItem::query()->where('product_id', $original->id)->count())->toBe(1);
    $syntheticProducts = Product::query()->where('sku', 'like', 'SYN-EVAL-TEST-A-%')->get();
    expect($syntheticProducts)->toHaveCount(12);
    foreach ($syntheticProducts as $product) {
        expect($product->name)->toStartWith('[SYNTHETIC]');
        if (! $product->tracks_stock) {
            expect($product->stock)->toBe(0)
                ->and(StockLog::query()->where('product_id', $product->id)->count())->toBe(0);
        } else {
            $sold = (int) SaleItem::query()->where('product_id', $product->id)->sum('quantity');
            $opening = StockLog::query()->where('product_id', $product->id)->where('action_type', 'restock')->sole();
            expect($product->stock)->toBe((int) $opening->new_stock - $sold)
                ->and($product->stock)->toBeGreaterThanOrEqual(100)
                ->and($product->stock)->toBeLessThanOrEqual(500)
                ->and(StockLog::query()->where('product_id', $product->id)->count())
                ->toBe(1 + SaleItem::query()->where('product_id', $product->id)->count());
        }
    }
});

test('synthetic append is replay safe after a committed checkpoint interruption', function (): void {
    $id = 'synthetic-'.Str::lower(Str::random(9));
    [$tenant, $actor] = provisionTestTenant($id, $id.'.test');
    initializeTestTenant($tenant);
    $profile = syntheticSalesProfile($tenant, $actor, ['sales' => 120]);
    $checkpoints = [];
    try {
        app(AppendSyntheticSales::class)->execute($actor, $profile, function (array $state) use (&$checkpoints): void {
            $checkpoints[] = $state['through_sequence'];
            if ($state['through_sequence'] === 100) {
                throw new RuntimeException('Simulated journal interruption after commit.');
            }
        });
        $this->fail('Expected the simulated interruption.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Simulated journal interruption after commit.');
    }
    expect($checkpoints)->toBe([100])->and(Sale::query()->count())->toBe(100);

    $resumed = app(AppendSyntheticSales::class)->execute($actor, $profile);
    expect($resumed['sales'])->toBe(120)
        ->and($resumed['created_this_run'])->toBe(20)
        ->and($resumed['replayed_this_run'])->toBe(100)
        ->and(Sale::query()->count())->toBe(120);
    $replayed = app(AppendSyntheticSales::class)->execute($actor, $profile);
    expect($replayed['created_this_run'])->toBe(0)
        ->and($replayed['replayed_this_run'])->toBe(120)
        ->and(Sale::query()->count())->toBe(120);
});

test('synthetic append refuses tenant and profile drift before adding sales', function (): void {
    $id = 'synthetic-'.Str::lower(Str::random(9));
    [$tenant, $actor] = provisionTestTenant($id, $id.'.test');
    initializeTestTenant($tenant);
    $profile = syntheticSalesProfile($tenant, $actor);
    app(AppendSyntheticSales::class)->execute($actor, $profile);
    expect(fn () => app(AppendSyntheticSales::class)->execute($actor, array_replace($profile, ['sales' => 21])))
        ->toThrow(RuntimeException::class);
    expect(Sale::query()->count())->toBe(20);

    tenancy()->end();
    $otherId = 'synthetic-'.Str::lower(Str::random(9));
    [$otherTenant] = provisionTestTenant($otherId, $otherId.'.test');
    initializeTestTenant($otherTenant);
    expect(fn () => app(AppendSyntheticSales::class)->execute($actor, $profile))
        ->toThrow(RuntimeException::class);
    expect(Product::query()->count())->toBe(0)
        ->and(Sale::query()->count())->toBe(0);
});

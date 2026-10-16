<?php

use App\Actions\Sales\RecordSaleAction;
use App\Actions\Sales\SyncOfflineSaleAction;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockLog;
use App\Support\Sales\ProductSaleIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

test('offline sale preserves its UTC millisecond sale time and replays without rewriting it', function (): void {
    [$tenant, $admin, $product] = timestampSaleFixture('preserve');
    $occurredAt = CarbonImmutable::now('UTC')->subDays(7)->setMilliseconds(123)
        ->format('Y-m-d\TH:i:s.v\Z');
    $payload = timestampSalePayload((string) Str::uuid(), $product, $occurredAt);
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';

    $created = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertCreated()
        ->assertJsonPath('data.occurred_at', $occurredAt)
        ->assertJsonPath('data.replayed', false);
    $saleId = $created->json('data.sale_id');

    initializeTestTenant($tenant);
    $sale = Sale::query()->findOrFail($saleId);
    expect($sale->occurred_at->utc()->format('Y-m-d\TH:i:s.v\Z'))->toBe($occurredAt)
        ->and($sale->saleTime()->utc()->format('Y-m-d\TH:i:s.v\Z'))->toBe($occurredAt)
        ->and($sale->created_at->greaterThan($sale->occurred_at))->toBeTrue()
        ->and(StockLog::query()->firstOrFail()->created_at->greaterThan($sale->occurred_at))->toBeTrue();
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)
        ->assertOk()
        ->assertJsonPath('data.replayed', true)
        ->assertJsonPath('data.occurred_at', $occurredAt)
        ->assertJsonPath('data.created_at', $created->json('data.created_at'));
    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, array_replace($payload, [
            'occurred_at' => CarbonImmutable::parse($occurredAt)->addSecond()->format('Y-m-d\TH:i:s.v\Z'),
        ]))
        ->assertConflict()
        ->assertJsonPath('code', 'idempotency_conflict');
    initializeTestTenant($tenant);
    expect(Sale::query()->count())->toBe(1)
        ->and(StockLog::query()->count())->toBe(1)
        ->and(Sale::query()->firstOrFail()->occurred_at->utc()->format('Y-m-d\TH:i:s.v\Z'))->toBe($occurredAt);
});

test('pre-timestamp operation accepts an upgraded replay only when its old hash matches', function (): void {
    [$tenant, $admin, $product] = timestampSaleFixture('legacy');
    $payload = timestampSalePayload((string) Str::uuid(), $product);
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';
    $created = $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $payload)->assertCreated();

    initializeTestTenant($tenant);
    expect(Sale::query()->findOrFail($created->json('data.sale_id'))->occurred_at)->toBeNull();
    tenancy()->end();

    $upgraded = array_replace($payload, [
        'occurred_at' => CarbonImmutable::now('UTC')->subDay()->setMilliseconds(456)
            ->format('Y-m-d\TH:i:s.v\Z'),
    ]);
    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, $upgraded)
        ->assertOk()
        ->assertJsonPath('data.replayed', true)
        ->assertJsonPath('data.occurred_at', CarbonImmutable::parse($created->json('data.created_at'))
            ->utc()->format('Y-m-d\TH:i:s.v\Z'));
    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, array_replace($upgraded, ['amount_paid' => '30.00']))
        ->assertConflict()
        ->assertJsonPath('code', 'idempotency_conflict');

    initializeTestTenant($tenant);
    $sale = Sale::query()->firstOrFail();
    expect($sale->occurred_at)->toBeNull()
        ->and($sale->saleTime()->equalTo($sale->created_at))->toBeTrue()
        ->and(Sale::query()->count())->toBe(1)
        ->and(StockLog::query()->count())->toBe(1);
});

test('offline sale rejects malformed or future times at HTTP and action boundaries', function (): void {
    [$tenant, $admin, $product] = timestampSaleFixture('invalid');
    $url = 'http://'.$tenant->domains->first()->domain.'/sales/offline-sync';
    $payload = timestampSalePayload((string) Str::uuid(), $product);

    foreach (['2026-02-30T12:00:00.000Z', '2026-02-01T12:00:00Z', '2026-02-01T12:00:00.000+00:00'] as $invalid) {
        $this->actingAs($admin, 'web')
            ->withSession(['tenant_context_id' => $tenant->id])
            ->postJson($url, array_replace($payload, ['occurred_at' => $invalid]))
            ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
    }

    $future = CarbonImmutable::now('UTC')->addMinutes(6)->format('Y-m-d\TH:i:s.v\Z');
    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->postJson($url, array_replace($payload, ['occurred_at' => $future]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('occurred_at')
        ->assertSee('device clock');

    initializeTestTenant($tenant);
    expect(fn () => app(SyncOfflineSaleAction::class)->execute(
        array_replace($payload, ['occurred_at' => $future]), $admin,
    ))->toThrow(ValidationException::class);
    expect(Sale::query()->count())->toBe(0)->and(StockLog::query()->count())->toBe(0);
});

test('direct sale gets server sale time and sale scopes include legacy receipt fallback', function (): void {
    [$tenant, $admin, $product] = timestampSaleFixture('direct');
    initializeTestTenant($tenant);
    $start = CarbonImmutable::now('UTC')->subMinute();
    $sale = app(RecordSaleAction::class)->execute([
        'cart_items' => [['id' => $product->id, 'quantity' => 1]],
        'amount_paid' => '20.00',
        'payment_method' => 'cash',
    ], $admin);
    $end = CarbonImmutable::now('UTC')->addMinute();

    expect($sale->fresh()->occurred_at)->not->toBeNull()
        ->and($sale->saleTime()->betweenIncluded($start, $end))->toBeTrue()
        ->and(Sale::query()->occurredBetween($start, $end)->count())->toBe(1)
        ->and(Sale::query()->occurredFrom($end)->count())->toBe(0);

    Sale::query()->whereKey($sale->id)->toBase()->update(['occurred_at' => null]);
    expect(Sale::query()->occurredBetween($start, $end)->count())->toBe(1)
        ->and(Sale::query()->latestOccurrence()->firstOrFail()->id)->toBe($sale->id);
});

function timestampSaleFixture(string $purpose): array
{
    $id = 'timestamp_'.$purpose.'_'.Str::lower(Str::random(8));
    $domain = 'timestamp-'.$purpose.'-'.Str::lower(Str::random(8)).'.test';
    [$tenant, $admin] = provisionTestTenant($id, $domain);
    initializeTestTenant($tenant);
    $product = Product::query()->create([
        'category_id' => null,
        'sku' => 'timestamp-'.Str::lower(Str::random(8)),
        'name' => 'Timestamp test product',
        'price' => '10.00',
        'cost' => '5.00',
        'stock' => 5,
        'low_stock_threshold' => 1,
        'uom' => 'piece',
        'alt_uom' => null,
        'alt_factor' => 1,
        'alt_price' => null,
        'is_active' => true,
    ]);
    tenancy()->end();

    return [$tenant, $admin, $product];
}

function timestampSalePayload(string $operationId, Product $product, ?string $occurredAt = null): array
{
    $payload = [
        'client_operation_id' => $operationId,
        'payment_method' => 'cash',
        'amount_paid' => '20.00',
        'discount' => '0.00',
        'expected_tax_basis_points' => 0,
        'cart_items' => [[
            'id' => $product->id,
            'quantity' => 1,
            'expected_unit_price' => '10.00',
            'expected_identity_version' => ProductSaleIdentity::version($product),
        ]],
    ];

    if ($occurredAt !== null) {
        $payload['occurred_at'] = $occurredAt;
    }

    return $payload;
}

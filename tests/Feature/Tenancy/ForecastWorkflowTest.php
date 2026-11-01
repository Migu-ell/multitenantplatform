<?php

use App\Actions\Forecasting\BuildProductHistory;
use App\Actions\Forecasting\SelectRecentTopSellers;
use App\Jobs\ForecastProductDemand;
use App\Jobs\PrepareForecastBatch;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Forecasting\ForecastCache;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config(['services.ml_forecasting_enabled' => true, 'services.ml_service_url' => 'http://forecast-test.invalid',
        'queue.connections.redis.driver' => 'redis', 'queue.connections.redis.central' => false,
        'queue.connections.redis.retry_after' => 180, 'queue.connections.redis.connection' => 'default',
        'services.forecasting.cache_connection' => 'cache']);
    $GLOBALS['forecast_batch_ids'] = [];
    Http::fake([]);
    Http::preventStrayRequests();
});

afterEach(function (): void {
    Carbon::setTestNow();
    $cache = app(ForecastCache::class);
    foreach ($GLOBALS['forecast_batch_ids'] ?? [] as $id) {
        $cache->store()->forget($cache->batchKey($id));
    }
    $GLOBALS['forecast_batch_ids'] = [];
});

test('Manila midnight expires old status and pins queued history to its original complete day', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-16 15:50:00', 'UTC'));
    [$tenant, $admin] = forecastBatchFixture();
    $product = forecastBatchProduct('SYN-MIDNIGHT');
    forecastBatchEligible($admin, $product);
    Bus::fake();
    tenancy()->end();
    $first = forecastBatchPost($this, $tenant, $admin)->assertAccepted()
        ->assertJsonPath('target_date', '2026-10-16')->json();
    $GLOBALS['forecast_batch_ids'][] = $first['batch_id'];

    Carbon::setTestNow(CarbonImmutable::parse('2026-10-16 16:05:00', 'UTC'));
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($first['status_url'])->assertNotFound();
    initializeTestTenant($tenant);
    $cache = app(ForecastCache::class);
    (new PrepareForecastBatch($tenant->id, $first['batch_id'], $cache->revision($tenant->id), $first['target_date']))
        ->handle($cache, app(SelectRecentTopSellers::class), app(BuildProductHistory::class));
    $state = $cache->store()->get($cache->batchKey($first['batch_id']));
    expect($state['products'])->toBe([]);
    $history = app(BuildProductHistory::class)->execute((string) $product->id, CarbonImmutable::parse('2026-10-15', 'Asia/Manila'));
    expect($history[count($history) - 1]['date'])->toBe('2026-10-15');
    Bus::assertNotDispatched(ForecastProductDemand::class);
});

function forecastBatchFixture(): array
{
    $id = 'forecast_batch_'.Str::lower(Str::random(10));
    [$tenant, $admin] = provisionTestTenant($id, str_replace('_', '-', $id).'.test');
    initializeTestTenant($tenant);

    return [$tenant, $admin];
}

function forecastBatchProduct(string $sku, bool $stock = true, bool $active = true): Product
{
    return Product::query()->create([
        'sku' => $sku, 'name' => 'Synthetic '.$sku, 'uom' => 'piece', 'price' => '10.00',
        'cost' => '1.00', 'stock' => 100, 'low_stock_threshold' => 1,
        'tracks_stock' => $stock, 'is_active' => $active,
    ]);
}

function forecastBatchSale($admin, Product $product, CarbonImmutable $time, int $quantity = 1): void
{
    $sale = Sale::query()->create([
        'cashier_id' => $admin->id, 'subtotal' => '10.00', 'discount_amount' => '0.00',
        'vat_amount' => '0.00', 'total_amount' => '10.00', 'amount_paid' => '10.00',
        'change_amount' => '0.00', 'payment_method' => 'cash', 'occurred_at' => $time,
    ]);
    SaleItem::query()->create([
        'sale_id' => $sale->id, 'product_id' => $product->id, 'name' => $product->name,
        'uom' => 'piece', 'quantity' => $quantity, 'unit_price' => '10.00', 'line_total' => '10.00',
    ]);
}

function forecastBatchEligible($admin, Product $product, int $recentQuantity = 1): void
{
    $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
    forecastBatchSale($admin, $product, $today->subDays(56)->addHours(12));
    for ($day = 13; $day >= 1; $day--) {
        forecastBatchSale($admin, $product, $today->subDays($day)->addHours(12), $recentQuantity);
    }
}

function forecastBatchPost($test, $tenant, $admin)
{
    return $test->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->postJson('http://'.$tenant->domains->first()->domain.'/analytics/forecast', []);
}

function forecastBatchResult(array $history): array
{
    $count = count($history);
    $last = CarbonImmutable::parse($history[$count - 1]['date']);
    $forecasts = [];
    for ($i = 1; $i <= ForecastCache::HORIZON; $i++) {
        $forecasts[] = ['date' => $last->addDays($i)->toDateString(), 'predicted_qty' => 3.0,
            'lower_bound' => 2.0, 'upper_bound' => 4.0];
    }

    return [
        'model_version' => config('services.forecasting.model_version'), 'data_points' => $count,
        'history_start' => $history[0]['date'], 'history_end' => $history[$count - 1]['date'],
        'winner' => 'prophet',
        'models' => [
            'baseline' => ['status' => 'standby'],
            'prophet' => ['status' => 'selected', 'forecasts' => $forecasts],
        ],
    ];
}

test('one generate request prepares and reuses a tenant batch without history SQL on status polls', function (): void {
    [$tenant, $admin] = forecastBatchFixture();
    $product = forecastBatchProduct('SYN-ONE');
    forecastBatchEligible($admin, $product);
    Bus::fake();
    tenancy()->end();

    $first = forecastBatchPost($this, $tenant, $admin)->assertAccepted()
        ->assertJsonPath('progress.total', 0)->json();
    $GLOBALS['forecast_batch_ids'][] = $first['batch_id'];
    forecastBatchPost($this, $tenant, $admin)->assertAccepted()
        ->assertJsonPath('batch_id', $first['batch_id']);
    Bus::assertDispatchedTimes(PrepareForecastBatch::class, 1);

    initializeTestTenant($tenant);
    (new PrepareForecastBatch($tenant->id, $first['batch_id'], app(ForecastCache::class)->revision($tenant->id), $first['target_date']))
        ->handle(app(ForecastCache::class), app(SelectRecentTopSellers::class), app(BuildProductHistory::class));
    Bus::assertDispatchedTimes(ForecastProductDemand::class, 1);
    $queries = [];
    DB::connection('tenant')->listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    tenancy()->end();
    $status = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($first['status_url'])->assertAccepted()->assertJsonPath('progress.total', 1)->json();
    expect($status['products'][0]['actuals'])->toHaveCount(30)
        ->and($status['products'][0]['status'])->toBe('pending')
        ->and(collect($queries)->filter(fn ($sql) => str_contains(strtolower($sql), 'sale_items')))->toBeEmpty();
});

test('shortlist filters eligibility and services before global top ten and breaks equal sales by id', function (): void {
    [$tenant, $admin] = forecastBatchFixture();
    $eligible = [];
    for ($i = 0; $i < 11; $i++) {
        $eligible[] = forecastBatchProduct(sprintf('SYN-%02d', $i));
        forecastBatchEligible($admin, $eligible[$i], $i < 2 ? 12 : 11 - $i);
    }
    $service = forecastBatchProduct('SYN-SERVICE', false);
    forecastBatchEligible($admin, $service, 100);
    $inactive = forecastBatchProduct('SYN-INACTIVE', true, false);
    forecastBatchEligible($admin, $inactive, 100);
    $short = forecastBatchProduct('SYN-SHORT');
    for ($day = 13; $day >= 1; $day--) {
        forecastBatchSale($admin, $short, CarbonImmutable::now('Asia/Manila')->startOfDay()->subDays($day)->addHours(12), 100);
    }

    $rows = app(SelectRecentTopSellers::class)
        ->execute(CarbonImmutable::now('Asia/Manila')->startOfDay()->subDay());
    expect($rows)->toHaveCount(10)
        ->and($rows->pluck('id')->all())->toBe(array_map(fn ($product) => $product->id, array_slice($eligible, 0, 10)))
        ->and((float) $rows[0]->units_sold_30d)->toBe(156.0);
});

test('v4 result publishes seven days starting today and revision change hides old batch', function (): void {
    [$tenant, $admin] = forecastBatchFixture();
    $product = forecastBatchProduct('SYN-V4');
    forecastBatchEligible($admin, $product);
    Bus::fake();
    tenancy()->end();
    $first = forecastBatchPost($this, $tenant, $admin)->assertAccepted()->json();
    $GLOBALS['forecast_batch_ids'][] = $first['batch_id'];
    initializeTestTenant($tenant);
    $cache = app(ForecastCache::class);
    $revision = $cache->revision($tenant->id);
    (new PrepareForecastBatch($tenant->id, $first['batch_id'], $revision, $first['target_date']))
        ->handle($cache, app(SelectRecentTopSellers::class), app(BuildProductHistory::class));
    $history = app(BuildProductHistory::class)->execute((string) $product->id);
    Http::fake(['http://forecast-test.invalid/forecast' => Http::response(forecastBatchResult($history))]);
    (new ForecastProductDemand($tenant->id, $cache->key($tenant->id, (string) $product->id, $history, ForecastCache::HORIZON),
        $history, ForecastCache::HORIZON, $first['batch_id'], (string) $product->id, $revision))->handle($cache);
    tenancy()->end();
    $complete = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($first['status_url'])->assertOk()->assertJsonPath('progress.completed', 1)->json();
    expect($complete['products'][0]['forecasts'][0]['date'])->toBe($first['target_date'])
        ->and((float) $complete['products'][0]['forecasts'][0]['predicted_qty'])->toBe(3.0);

    initializeTestTenant($tenant);
    $cache->invalidateTenant($tenant->id);
    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($first['status_url'])->assertNotFound();
    forecastBatchPost($this, $tenant, $admin)->assertAccepted()
        ->assertJsonPath('status', 'pending');
    Http::assertSentCount(1);
});

test('today sale and stock changes preserve revision while historical insert commits and rollback behaves atomically', function (): void {
    [$tenant, $admin] = forecastBatchFixture();
    $product = forecastBatchProduct('SYN-REVISION');
    $cache = app(ForecastCache::class);
    $initial = $cache->revision($tenant->id);
    $product->update(['stock' => 99, 'price' => '11.00']);
    forecastBatchSale($admin, $product, CarbonImmutable::now('Asia/Manila')->startOfDay()->addHour());
    expect($cache->revision($tenant->id))->toBe($initial);

    DB::connection('tenant')->beginTransaction();
    forecastBatchSale($admin, $product, CarbonImmutable::now('Asia/Manila')->startOfDay()->subDay()->addHour());
    expect($cache->revision($tenant->id))->not->toBe($initial);
    DB::connection('tenant')->rollBack();
    expect($cache->revision($tenant->id))->toBe($initial);

    forecastBatchSale($admin, $product, CarbonImmutable::now('Asia/Manila')->startOfDay()->subDay()->addHour());
    expect($cache->revision($tenant->id))->not->toBe($initial);
});

test('batch status is tenant scoped and the same user cannot read another tenant batch', function (): void {
    [$a, $adminA] = forecastBatchFixture();
    Bus::fake();
    tenancy()->end();
    $first = forecastBatchPost($this, $a, $adminA)->assertAccepted()->json();
    $GLOBALS['forecast_batch_ids'][] = $first['batch_id'];
    [$b, $adminB] = forecastBatchFixture();
    tenancy()->end();

    $this->actingAs($adminB, 'web')->withSession(['tenant_context_id' => $b->id])
        ->getJson('http://'.$b->domains->first()->domain.'/analytics/forecast/'.$first['batch_id'].'/status')
        ->assertNotFound();
});

test('shortlist requires both 56 complete days and 14 positive days', function (): void {
    [$tenant, $admin] = forecastBatchFixture();
    $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
    $shortDays = forecastBatchProduct('SYN-55-DAYS');
    forecastBatchSale($admin, $shortDays, $today->subDays(55)->addHour());
    for ($day = 13; $day >= 1; $day--) {
        forecastBatchSale($admin, $shortDays, $today->subDays($day)->addHour());
    }
    $fewSales = forecastBatchProduct('SYN-13-SALES');
    forecastBatchSale($admin, $fewSales, $today->subDays(56)->addHour());
    for ($day = 12; $day >= 1; $day--) {
        forecastBatchSale($admin, $fewSales, $today->subDays($day)->addHour());
    }
    $valid = forecastBatchProduct('SYN-VALID');
    forecastBatchEligible($admin, $valid);

    $rows = app(SelectRecentTopSellers::class)->execute($today->subDay());
    expect($rows->pluck('id')->all())->toBe([$valid->id]);
});

test('cashier cannot submit or read forecast batch status', function (): void {
    [$tenant, $admin] = forecastBatchFixture();
    $cashier = User::query()->create([
        'name' => 'Synthetic cashier', 'email' => 'cashier-'.Str::random(8).'@example.test',
        'password' => 'password', 'role' => 'cashier', 'is_active' => true,
    ]);
    Bus::fake();
    tenancy()->end();
    $first = forecastBatchPost($this, $tenant, $admin)->assertAccepted()->json();
    $GLOBALS['forecast_batch_ids'][] = $first['batch_id'];
    forecastBatchPost($this, $tenant, $cashier)->assertForbidden();
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($first['status_url'])->assertForbidden();
});

test('worker reuses a completed product forecast without contacting Python', function (): void {
    [$tenant, $admin] = forecastBatchFixture();
    $product = forecastBatchProduct('SYN-CACHED');
    forecastBatchEligible($admin, $product);
    $history = app(BuildProductHistory::class)->execute((string) $product->id);
    $cache = app(ForecastCache::class);
    $key = $cache->key($tenant->id, (string) $product->id, $history, ForecastCache::HORIZON);
    $cache->store()->put($key, ['status' => 'complete', 'result' => forecastBatchResult($history)], 3600);
    Bus::fake();
    tenancy()->end();
    $first = forecastBatchPost($this, $tenant, $admin)->assertAccepted()->json();
    $GLOBALS['forecast_batch_ids'][] = $first['batch_id'];
    initializeTestTenant($tenant);
    (new PrepareForecastBatch($tenant->id, $first['batch_id'], $cache->revision($tenant->id), $first['target_date']))
        ->handle($cache, app(SelectRecentTopSellers::class), app(BuildProductHistory::class));
    $state = $cache->store()->get($cache->batchKey($first['batch_id']));
    expect($state['status'])->toBe('complete')
        ->and($state['products'][0]['forecasts'][0]['date'])->toBe($first['target_date']);
    Bus::assertNotDispatched(ForecastProductDemand::class);
    Http::assertNothingSent();
    $cache->store()->forget($key);
});

test('batch reports partial failure without exposing model diagnostics', function (): void {
    [$tenant, $admin] = forecastBatchFixture();
    $firstProduct = forecastBatchProduct('SYN-PARTIAL-A');
    $secondProduct = forecastBatchProduct('SYN-PARTIAL-B');
    forecastBatchEligible($admin, $firstProduct, 2);
    forecastBatchEligible($admin, $secondProduct);
    Bus::fake();
    tenancy()->end();
    $batch = forecastBatchPost($this, $tenant, $admin)->assertAccepted()->json();
    $GLOBALS['forecast_batch_ids'][] = $batch['batch_id'];
    initializeTestTenant($tenant);
    $cache = app(ForecastCache::class);
    $revision = $cache->revision($tenant->id);
    (new PrepareForecastBatch($tenant->id, $batch['batch_id'], $revision, $batch['target_date']))
        ->handle($cache, app(SelectRecentTopSellers::class), app(BuildProductHistory::class));

    $historyA = app(BuildProductHistory::class)->execute((string) $firstProduct->id);
    $historyB = app(BuildProductHistory::class)->execute((string) $secondProduct->id);
    Http::fake(['http://forecast-test.invalid/forecast' => Http::sequence()
        ->push(['error' => 'unavailable'], 503)->push(forecastBatchResult($historyB))]);
    (new ForecastProductDemand($tenant->id, $cache->key($tenant->id, (string) $firstProduct->id, $historyA, ForecastCache::HORIZON),
        $historyA, ForecastCache::HORIZON, $batch['batch_id'], (string) $firstProduct->id, $revision))->handle($cache);
    (new ForecastProductDemand($tenant->id, $cache->key($tenant->id, (string) $secondProduct->id, $historyB, ForecastCache::HORIZON),
        $historyB, ForecastCache::HORIZON, $batch['batch_id'], (string) $secondProduct->id, $revision))->handle($cache);
    tenancy()->end();
    $response = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($batch['status_url'])->assertOk()
        ->assertJsonPath('progress.total', 2)
        ->assertJsonPath('progress.completed', 1)
        ->assertJsonPath('progress.unavailable', 1)->json();
    expect(collect($response['products'])->pluck('status')->sort()->values()->all())->toBe(['complete', 'unavailable'])
        ->and(json_encode($response))->not->toContain('mae', 'winner', 'prophet', 'sarima');
    $cache->store()->forget($cache->key($tenant->id, (string) $firstProduct->id, $historyA, ForecastCache::HORIZON));
    $cache->store()->forget($cache->key($tenant->id, (string) $secondProduct->id, $historyB, ForecastCache::HORIZON));
});

test('worker accepts baseline winner and rejects malformed selected-only responses', function (string $case): void {
    [$tenant, $admin] = forecastBatchFixture();
    $product = forecastBatchProduct('SYN-CONTRACT');
    forecastBatchEligible($admin, $product);
    $history = app(BuildProductHistory::class)->execute((string) $product->id);
    $cache = app(ForecastCache::class);
    $key = $cache->key($tenant->id, (string) $product->id, $history, ForecastCache::HORIZON);
    $result = forecastBatchResult($history);
    if ($case === 'baseline') {
        $points = array_map(fn ($row) => ['date' => $row['date'], 'predicted_qty' => $row['predicted_qty']], $result['models']['prophet']['forecasts']);
        $result['winner'] = 'baseline';
        $result['models']['baseline'] = ['status' => 'selected', 'forecasts' => $points];
        $result['models']['prophet'] = ['status' => 'unavailable', 'error' => 'Model is currently unavailable.'];
    } elseif ($case === 'version') {
        $result['model_version'] = 'old';
    } elseif ($case === 'winner') {
        $result['winner'] = 'baseline';
    } elseif ($case === 'future') {
        $result['models']['baseline']['forecasts'] = $result['models']['prophet']['forecasts'];
    } elseif ($case === 'date') {
        $result['models']['prophet']['forecasts'][1]['date'] = $history[count($history) - 1]['date'];
    } elseif ($case === 'count') {
        array_pop($result['models']['prophet']['forecasts']);
    } elseif ($case === 'bounds') {
        $result['models']['prophet']['forecasts'][0]['lower_bound'] = 4;
    } elseif ($case === 'missing-bound') {
        unset($result['models']['prophet']['forecasts'][0]['upper_bound']);
    }
    Http::fake(['http://forecast-test.invalid/forecast' => Http::response($result)]);
    (new ForecastProductDemand($tenant->id, $key, $history, ForecastCache::HORIZON))->handle($cache);
    expect($cache->store()->get($key)['status'])->toBe($case === 'baseline' ? 'complete' : 'unavailable');
    $cache->store()->forget($key);
})->with(['baseline', 'version', 'winner', 'future', 'date', 'count', 'bounds', 'missing-bound']);

test('queue configuration and tenant context guard fitting', function (): void {
    config(['queue.connections.redis.retry_after' => 95]);
    expect(fn () => new ForecastProductDemand('tenant-a', 'key', [], 2))->toThrow(RuntimeException::class);
    config(['queue.connections.redis.retry_after' => 180]);
    [$tenant, $admin] = forecastBatchFixture();
    $product = forecastBatchProduct('SYN-CONTEXT');
    forecastBatchEligible($admin, $product);
    $history = app(BuildProductHistory::class)->execute((string) $product->id);
    $job = new ForecastProductDemand($tenant->id, 'synthetic-key', $history, ForecastCache::HORIZON);
    tenancy()->end();
    expect(fn () => $job->handle(app(ForecastCache::class)))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

test('seven dated results are reused beyond an hour and survive batch-cache loss without another fit', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-30 06:00:00', 'Asia/Manila'));
    [$tenant, $admin] = forecastBatchFixture();
    $product = forecastBatchProduct('SYN-DAILY-REUSE');
    forecastBatchEligible($admin, $product);
    Bus::fake();
    tenancy()->end();
    $first = forecastBatchPost($this, $tenant, $admin)->assertAccepted()
        ->assertJsonPath('target_date', '2026-10-30')->assertJsonPath('horizon', 7)
        ->assertJsonPath('forecast_end_date', '2026-11-05')->json();
    $GLOBALS['forecast_batch_ids'][] = $first['batch_id'];
    initializeTestTenant($tenant);
    $cache = app(ForecastCache::class);
    $revision = $cache->revision($tenant->id);
    $history = app(BuildProductHistory::class)->execute((string) $product->id);
    $key = $cache->key($tenant->id, (string) $product->id, $history, 7);
    (new PrepareForecastBatch($tenant->id, $first['batch_id'], $revision, $first['target_date']))
        ->handle($cache, app(SelectRecentTopSellers::class), app(BuildProductHistory::class));
    Http::fake(['http://forecast-test.invalid/forecast' => Http::response(forecastBatchResult($history))]);
    (new ForecastProductDemand($tenant->id, $key, $history, 7, $first['batch_id'], (string) $product->id, $revision))->handle($cache);
    $complete = $cache->store()->get($cache->batchKey($first['batch_id']));
    expect($complete['products'][0]['forecasts'])->toHaveCount(7)
        ->and(array_column($complete['products'][0]['forecasts'], 'date'))->toBe([
            '2026-10-30', '2026-10-31', '2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05',
        ]);
    $store = $cache->store()->getStore();
    $ttl = $store->getRedis()->connection('cache')->ttl($store->getPrefix().$key);
    expect($ttl)->toBeGreaterThan(64790)->toBeLessThanOrEqual(64800);
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-30 09:00:00', 'Asia/Manila'));
    tenancy()->end();
    forecastBatchPost($this, $tenant, $admin)->assertOk()->assertJsonPath('generated_at', $complete['generated_at']);
    Bus::assertDispatchedTimes(PrepareForecastBatch::class, 1);
    initializeTestTenant($tenant);
    $cache->store()->forget($cache->batchKey($first['batch_id']));
    tenancy()->end();
    forecastBatchPost($this, $tenant, $admin)->assertAccepted();
    initializeTestTenant($tenant);
    (new PrepareForecastBatch($tenant->id, $first['batch_id'], $revision, $first['target_date']))
        ->handle($cache, app(SelectRecentTopSellers::class), app(BuildProductHistory::class));
    $recovered = $cache->store()->get($cache->batchKey($first['batch_id']));
    expect($recovered['status'])->toBe('complete')->and($recovered['generated_at'])->toBe($complete['generated_at']);
    Http::assertSentCount(1);
    $cache->store()->forget($key);
});

test('a result finishing after Manila midnight is discarded instead of being published for yesterday', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-30 23:59:00', 'Asia/Manila'));
    [$tenant, $admin] = forecastBatchFixture();
    $product = forecastBatchProduct('SYN-LATE-FIT');
    forecastBatchEligible($admin, $product);
    $history = app(BuildProductHistory::class)->execute((string) $product->id);
    $cache = app(ForecastCache::class);
    $key = $cache->key($tenant->id, (string) $product->id, $history, 7);
    Http::fake(['http://forecast-test.invalid/forecast' => function () use ($history) {
        Carbon::setTestNow(CarbonImmutable::parse('2026-10-31 00:01:00', 'Asia/Manila'));

        return Http::response(forecastBatchResult($history));
    }]);
    (new ForecastProductDemand($tenant->id, $key, $history, 7))->handle($cache);
    expect($cache->store()->get($key))->toBeNull();
    Http::assertSentCount(1);
});

test('a malformed cached model result is recomputed rather than marked complete', function (): void {
    [$tenant, $admin] = forecastBatchFixture();
    $product = forecastBatchProduct('SYN-BAD-CACHE');
    forecastBatchEligible($admin, $product);
    $history = app(BuildProductHistory::class)->execute((string) $product->id);
    $cache = app(ForecastCache::class);
    $key = $cache->key($tenant->id, (string) $product->id, $history, 7);
    $bad = forecastBatchResult($history);
    array_pop($bad['models']['prophet']['forecasts']);
    $cache->store()->put($key, ['status' => 'complete', 'result' => $bad], 300);
    Bus::fake();
    tenancy()->end();
    $first = forecastBatchPost($this, $tenant, $admin)->assertAccepted()->json();
    $GLOBALS['forecast_batch_ids'][] = $first['batch_id'];
    initializeTestTenant($tenant);
    (new PrepareForecastBatch($tenant->id, $first['batch_id'], $cache->revision($tenant->id), $first['target_date']))
        ->handle($cache, app(SelectRecentTopSellers::class), app(BuildProductHistory::class));
    expect($cache->store()->get($cache->batchKey($first['batch_id']))['products'][0]['status'])->toBe('pending');
    Bus::assertDispatchedTimes(ForecastProductDemand::class, 1);
    $cache->store()->forget($key);
});

test('renders the implemented forecast view for isolated synthetic browser checks', function (): void {
    [$tenant, $admin] = forecastBatchFixture();
    $this->withVite();
    app(Vite::class)->useHotFile(storage_path('framework/testing/forecast-no-hot-file'));
    tenancy()->end();
    $html = $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get('http://'.$tenant->domains->first()->domain.'/analytics')->assertOk()->getContent();
    $html = str_replace('http://'.$tenant->domains->first()->domain, 'http://localhost:18084', $html);
    file_put_contents(storage_path('framework/testing/forecast-next-preview.html'), $html);
    expect($html)->toContain('forecast-day-select', 'forecast-window');
});

test('submission crossing Manila midnight returns a batch for the new day', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-30 23:59:59', 'Asia/Manila'));
    [$tenant, $admin] = forecastBatchFixture();
    $submitted = [];
    Bus::partialMock()->shouldReceive('dispatch')->twice()->andReturnUsing(function ($job) use (&$submitted) {
        $submitted[] = $job->targetDate;
        $GLOBALS['forecast_batch_ids'][] = $job->batchId;
        if (count($submitted) === 1) {
            Carbon::setTestNow(CarbonImmutable::parse('2026-10-31 00:00:01', 'Asia/Manila'));
        }
    });
    tenancy()->end();
    forecastBatchPost($this, $tenant, $admin)->assertAccepted()->assertJsonPath('target_date', '2026-10-31');
    expect($submitted)->toBe(['2026-10-30', '2026-10-31']);
});

test('submission retries a changed history revision before returning its status URL', function (): void {
    [$tenant, $admin] = forecastBatchFixture();
    $initial = app(ForecastCache::class)->revision($tenant->id);
    $submitted = [];
    Bus::partialMock()->shouldReceive('dispatch')->twice()->andReturnUsing(function ($job) use (&$submitted, $tenant) {
        $submitted[] = $job->revision;
        $GLOBALS['forecast_batch_ids'][] = $job->batchId;
        if (count($submitted) === 1) {
            app(ForecastCache::class)->invalidateTenant($tenant->id);
        }
    });
    tenancy()->end();
    $response = forecastBatchPost($this, $tenant, $admin)->assertAccepted()->json();
    expect($submitted)->toHaveCount(2)->and($submitted[0])->toBe($initial)->and($submitted[1])->not->toBe($initial);
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->getJson($response['status_url'])->assertAccepted();
});

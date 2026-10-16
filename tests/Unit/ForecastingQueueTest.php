<?php

use App\Jobs\ForecastProductDemand;
use App\Services\Forecasting\ForecastCache;
use Tests\TestCase;

uses(TestCase::class);

test('forecast cache identity includes tenant product history and horizon', function () {
    $cache = new ForecastCache;
    $history = [['date' => '2026-01-01', 'quantity' => 2]];
    $key = $cache->key('tenant-a', 'product-a', $history, 7);
    expect($cache->key('tenant-a', 'product-a', $history, 7))->toBe($key)
        ->and($cache->key('tenant-b', 'product-a', $history, 7))->not->toBe($key)
        ->and($cache->key('tenant-a', 'product-b', $history, 7))->not->toBe($key)
        ->and($cache->key('tenant-a', 'product-a', $history, 30))->not->toBe($key)
        ->and($cache->key('tenant-a', 'product-a', [['date' => '2026-01-01', 'quantity' => 3]], 7))->not->toBe($key);
});

test('forecast fitting cannot use synchronous or central queue and requires lease greater than timeout', function (array $configuration) {
    config(['queue.connections.redis' => $configuration]);
    expect(fn () => new ForecastProductDemand('tenant-a', 'key', [], 7))->toThrow(RuntimeException::class);
})->with([
    'sync' => [['driver' => 'sync', 'retry_after' => 120]],
    'central' => [['driver' => 'redis', 'central' => true, 'connection' => 'default', 'retry_after' => 120]],
    'short lease' => [['driver' => 'redis', 'connection' => 'default', 'retry_after' => 95]],
]);

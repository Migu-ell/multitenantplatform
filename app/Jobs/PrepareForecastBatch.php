<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Forecasting\BuildProductHistory;
use App\Actions\Forecasting\SelectRecentTopSellers;
use App\Services\Forecasting\ForecastCache;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class PrepareForecastBatch implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 95;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $tenantId, public readonly string $batchId, public readonly string $revision, public readonly string $targetDate)
    {
        ForecastProductDemand::assertQueueConfiguration($this->timeout);
        $this->onConnection('redis')->onQueue('forecasts');
    }

    public function handle(ForecastCache $cache, SelectRecentTopSellers $select, BuildProductHistory $buildHistory): void
    {
        if (! tenancy()->initialized || (string) tenant('id') !== $this->tenantId) {
            throw new RuntimeException('Forecast tenant context missing.');
        }
        if ($cache->revision($this->tenantId) !== $this->revision) {
            return;
        }
        $yesterday = CarbonImmutable::parse($this->targetDate, 'Asia/Manila')->subDays(2);
        $products = [];
        $fits = [];
        foreach ($select->execute($yesterday) as $product) {
            $history = $buildHistory->execute((string) $product->id, $yesterday);
            if (count($history) < 56 || count(array_filter($history, fn (array $row): bool => $row['quantity'] > 0)) < 14) {
                continue;
            }
            $key = $cache->key($this->tenantId, (string) $product->id, $history, 2);
            $cached = $cache->store()->get($key);
            $status = ($cached['status'] ?? null) === 'complete' ? 'complete' : 'pending';
            $products[] = [
                'id' => (string) $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'units_sold_30d' => (float) $product->units_sold_30d,
                'actuals' => $this->actuals($history, $yesterday),
                'status' => $status,
                'forecast' => $status === 'complete' ? ForecastProductDemand::tomorrow($cached['result'], $this->targetDate) : null,
            ];
            if ($status !== 'complete') {
                $fits[] = [$key, $history, (string) $product->id];
            }
        }
        if ($cache->revision($this->tenantId) !== $this->revision
            || CarbonImmutable::now('Asia/Manila')->startOfDay()->addDay()->toDateString() !== $this->targetDate) {
            return;
        }
        $store = $cache->store();
        $batchKey = $cache->batchKey($this->batchId);
        $state = $store->get($batchKey);
        if (! is_array($state) || ($state['revision'] ?? null) !== $this->revision) {
            return;
        }
        $state['products'] = $products;
        $state['status'] = count($fits) === 0 ? 'complete' : 'pending';
        $state['generated_at'] = count($fits) === 0 ? now()->toIso8601String() : null;
        $state['progress'] = ['total' => count($products), 'completed' => count($products) - count($fits), 'unavailable' => 0];
        $state['history_end'] = $yesterday->toDateString();
        $store->put($batchKey, $state, $state['status'] === 'complete' && $state['progress']['unavailable'] > 0 ? 300 : 3600);
        foreach ($fits as [$key, $history, $productId]) {
            ForecastProductDemand::dispatch($this->tenantId, $key, $history, 2, $this->batchId, $productId, $this->revision);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Forecast batch preparation unavailable.', ['exception' => $exception === null ? null : $exception::class]);
        $cache = app(ForecastCache::class);
        $key = $cache->batchKey($this->batchId);
        $state = $cache->store()->get($key);
        if (is_array($state) && ($state['revision'] ?? null) === $this->revision) {
            $state['status'] = 'unavailable';
            $cache->store()->put($key, $state, 300);
        }
    }

    private function actuals(array $history, CarbonImmutable $yesterday): array
    {
        $byDate = array_column($history, 'quantity', 'date');
        $actuals = [];
        for ($index = 29; $index >= 0; $index--) {
            $date = $yesterday->subDays($index)->toDateString();
            $actuals[] = ['date' => $date, 'quantity' => (float) ($byDate[$date] ?? 0)];
        }

        return $actuals;
    }
}

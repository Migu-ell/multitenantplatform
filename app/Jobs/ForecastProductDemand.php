<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Forecasting\ForecastCache;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class ForecastProductDemand implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 95;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $tenantId, public readonly string $cacheKey, public readonly array $history, public readonly int $horizon, public readonly ?string $batchId = null, public readonly ?string $productId = null, public readonly ?string $revision = null)
    {
        self::assertQueueConfiguration($this->timeout);
        $this->onConnection('redis')->onQueue('forecasts');
    }

    public static function assertQueueConfiguration(int $timeout): void
    {
        $connection = config('queue.connections.redis');
        if (($connection['driver'] ?? null) !== 'redis' || ($connection['central'] ?? false)
            || ($connection['retry_after'] ?? 0) <= $timeout
            || in_array($connection['connection'] ?? '', config('tenancy.redis.prefixed_connections', []), true)) {
            throw new RuntimeException('Forecast queue configuration is unsafe.');
        }
    }

    public function handle(ForecastCache $cache): void
    {
        if (! tenancy()->initialized || (string) tenant('id') !== $this->tenantId) {
            throw new RuntimeException('Forecast tenant context missing.');
        }
        if ($this->revision !== null && $cache->revision($this->tenantId) !== $this->revision) {
            return;
        }
        $targetDate = CarbonImmutable::parse($this->history[count($this->history) - 1]['date'])->addDays(2)->toDateString();
        if ($this->batchId !== null && CarbonImmutable::now('Asia/Manila')->startOfDay()->addDay()->toDateString() !== $targetDate) {
            return;
        }
        $existing = $cache->store()->get($this->cacheKey);
        if (($existing['status'] ?? null) === 'complete') {
            $tomorrow = self::tomorrow($existing['result'], $targetDate);
            if ($tomorrow !== null) {
                $this->finishBatch($cache, 'complete', $tomorrow);

                return;
            }
        }
        if (config('services.ml_forecasting_enabled', false) !== true) {
            $this->unavailable($cache);

            return;
        }
        try {
            $response = Http::connectTimeout(3)->timeout(85)
                ->withHeaders(['X-Forecast-Key' => (string) config('services.forecasting.key')])
                ->post(rtrim((string) config('services.ml_service_url'), '/').'/forecast', ['history' => $this->history, 'horizon' => $this->horizon]);
            $result = $response->json();
            if (! $response->successful() || ! is_array($result) || ! $this->validResult($result)) {
                throw new RuntimeException('Invalid forecast response.');
            }
            $result['generated_at'] = now()->toIso8601String();
            $result['assumptions'] = 'Complete Manila calendar days; days without recorded sales are zero. Closures, missing records and stockouts are not distinguished.';
            if ($this->revision !== null && $cache->revision($this->tenantId) !== $this->revision) {
                return;
            }
            $cache->store()->put($this->cacheKey, ['status' => 'complete', 'result' => $result], 3600);
            $this->finishBatch($cache, 'complete', self::tomorrow($result, $targetDate));
        } catch (Throwable $exception) {
            Log::warning('Forecast computation unavailable.', ['exception' => $exception::class]);
            $this->unavailable($cache);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->unavailable(app(ForecastCache::class));
    }

    private function validResult(array $result): bool
    {
        $count = count($this->history);
        $holdout = min(28, intdiv($count, 4));
        if (($result['model_version'] ?? null) !== config('services.forecasting.model_version')
            || ($result['data_points'] ?? null) !== $count
            || ($result['train_size'] ?? null) !== $count - $holdout
            || ($result['test_size'] ?? null) !== $holdout
            || ($result['history_start'] ?? null) !== $this->history[0]['date']
            || ($result['history_end'] ?? null) !== $this->history[$count - 1]['date']
            || ($result['evaluation_start'] ?? null) !== $this->history[$count - $holdout]['date']
            || ($result['evaluation_end'] ?? null) !== $this->history[$count - 1]['date']
            || ! is_array($result['models'] ?? null)
            || count($result['models']) !== 3) {
            return false;
        }
        $scores = [];
        $available = [];
        $start = CarbonImmutable::parse($this->history[$count - 1]['date'])->addDay();
        foreach (['baseline', 'sarima', 'prophet'] as $name) {
            $model = $result['models'][$name] ?? null;
            if (! is_array($model)) {
                return false;
            }
            if (($model['status'] ?? null) === 'unavailable' && $name !== 'baseline') {
                if (($model['error'] ?? null) !== 'Model is currently unavailable.' || isset($model['mae']) || isset($model['forecasts'])) {
                    return false;
                }

                continue;
            }
            $status = $model['status'] ?? null;
            if (! in_array($status, ['selected', 'evaluated', 'refit_failed'], true) || ! $this->quantity($model['mae'] ?? null)
                || ($name === 'baseline' && $status === 'refit_failed')) {
                return false;
            }
            $scores[$name] = $model['mae'];
            if ($status !== 'selected') {
                if (isset($model['forecasts']) || ($status === 'refit_failed' && ($model['error'] ?? null) !== 'Model is currently unavailable.')) {
                    return false;
                }

                continue;
            }
            if (! is_array($model['forecasts'] ?? null) || ! array_is_list($model['forecasts'])
                || count($model['forecasts']) !== $this->horizon) {
                return false;
            }
            $available[] = $name;
            foreach ($model['forecasts'] as $index => $row) {
                if (! is_array($row) || ($row['date'] ?? null) !== $start->addDays($index)->toDateString()
                    || ! $this->quantity($row['predicted_qty'] ?? null)) {
                    return false;
                }
                $hasBounds = array_key_exists('lower_bound', $row) || array_key_exists('upper_bound', $row);
                if ($hasBounds && (! $this->quantity($row['lower_bound'] ?? null) || ! $this->quantity($row['upper_bound'] ?? null)
                    || $row['lower_bound'] > $row['predicted_qty'] || $row['upper_bound'] < $row['predicted_qty'])) {
                    return false;
                }
            }
        }
        $winner = $result['winner'] ?? null;
        if (! is_string($winner) || $available !== [$winner]) {
            return false;
        }
        $ranking = array_keys($scores);
        usort($ranking, fn (string $left, string $right): int => ($scores[$left] <=> $scores[$right]) ?: (array_search($left, ['baseline', 'sarima', 'prophet'], true) <=> array_search($right, ['baseline', 'sarima', 'prophet'], true)));
        foreach ($ranking as $name) {
            if ($name === $winner) {
                return true;
            }
            if (($result['models'][$name]['status'] ?? null) !== 'refit_failed') {
                return false;
            }
        }

        return false;
    }

    private function quantity(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 1000000;
    }

    private function unavailable(ForecastCache $cache): void
    {
        if ($this->revision !== null && $cache->revision($this->tenantId) !== $this->revision) {
            return;
        }
        $cache->store()->put($this->cacheKey, ['status' => 'unavailable', 'error' => 'Forecasting is currently unavailable. Try again later.'], 300);
        $this->finishBatch($cache, 'unavailable', null);
    }

    public static function tomorrow(array $result, string $targetDate): ?array
    {
        foreach ($result['models'][$result['winner']]['forecasts'] ?? [] as $point) {
            if (($point['date'] ?? null) === $targetDate) {
                return $point;
            }
        }

        return null;
    }

    private function finishBatch(ForecastCache $cache, string $status, ?array $forecast): void
    {
        if ($this->batchId === null || $this->productId === null) {
            return;
        }
        $store = $cache->store();
        $lock = $store->lock('batch-lock:'.$this->batchId, 10);
        $lock->block(5, function () use ($cache, $store, $status, $forecast): void {
            $key = $cache->batchKey($this->batchId);
            $state = $store->get($key);
            if (! is_array($state) || ($state['revision'] ?? null) !== $this->revision || $cache->revision($this->tenantId) !== $this->revision) {
                return;
            }
            foreach ($state['products'] as &$product) {
                if ($product['id'] === $this->productId && $product['status'] === 'pending') {
                    $product['status'] = $status;
                    $product['forecast'] = $forecast;
                    $state['progress'][$status === 'complete' ? 'completed' : 'unavailable']++;
                    break;
                }
            }
            unset($product);
            if ($state['progress']['completed'] + $state['progress']['unavailable'] >= $state['progress']['total']) {
                $state['status'] = 'complete';
                $state['generated_at'] = now()->toIso8601String();
            }
            $store->put($key, $state, $state['status'] === 'complete' && $state['progress']['unavailable'] > 0 ? 300 : 3600);
        });
    }
}

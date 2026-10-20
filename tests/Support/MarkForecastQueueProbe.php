<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Forecasting\ForecastCache;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class MarkForecastQueueProbe implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public string $key, public float $submittedAt)
    {
        $this->onConnection('redis')->onQueue('forecast-priority-probe-20261016');
    }

    public function handle(ForecastCache $cache): void
    {
        if (! tenancy()->initialized || (string) tenant('id') !== 'browser-e2e') {
            throw new \RuntimeException('Synthetic queue probe tenant mismatch.');
        }
        $cache->store()->put($this->key, ['latency_seconds' => microtime(true) - $this->submittedAt], 600);
    }
}

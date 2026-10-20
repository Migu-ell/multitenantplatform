<?php

declare(strict_types=1);

use App\Actions\Testing\BrowserFixtureManager;
use App\Jobs\ForecastProductDemand;
use App\Models\Tenant;
use App\Services\Forecasting\ForecastCache;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\MarkForecastQueueProbe;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
config(['services.ml_forecasting_enabled' => true, 'services.ml_service_url' => 'http://forecast-verification:8000',
    'services.forecasting.key' => 'synthetic-local-forecast-verification', 'queue.connections.redis.retry_after' => 960]);
$cache = app(ForecastCache::class);
$path = storage_path('framework/testing/forecast-queue-probe-20261016.json');
$mode = $argv[1] ?? '';
if ($mode === 'dispatch') {
    $run = bin2hex(random_bytes(12));
    $state = ['started_at' => microtime(true), 'keys' => [], 'priority_key' => 'probe-priority:'.$run];
    tenancy()->initialize(Tenant::query()->findOrFail('browser-e2e'));
    try {
        for ($product = 0; $product < 10; $product++) {
            $history = [];
            $start = new DateTimeImmutable('2025-01-01');
            for ($day = 0; $day < 365; $day++) {
                $history[] = ['date' => $start->modify("+{$day} days")->format('Y-m-d'),
                    'quantity' => 4 + ($day % 7) * 2 + ($day % 13 === 0 ? 5 : 0) + $product];
            }
            $key = $cache->key('browser-e2e', 'queue-probe-'.$run.'-'.$product, $history, 2);
            $state['keys'][] = $key;
            ForecastProductDemand::dispatch('browser-e2e', $key, $history, 2)->onQueue('forecast-batch-probe-20261016');
        }
    } finally {
        tenancy()->end();
    }
    file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR));
    echo "Ten synthetic jobs dispatched to an isolated verification queue.\n";
} elseif ($mode === 'priority') {
    $state = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    tenancy()->initialize(Tenant::query()->findOrFail('browser-e2e'));
    try {
        MarkForecastQueueProbe::dispatch($state['priority_key'], microtime(true));
    } finally {
        tenancy()->end();
    }
    echo "Higher-priority synthetic marker dispatched.\n";
} elseif ($mode === 'worker') {
    $started = microtime(true);
    Artisan::call('queue:work', ['connection' => 'redis',
        '--queue' => 'forecast-priority-probe-20261016,forecast-batch-probe-20261016',
        '--stop-when-empty' => true, '--tries' => 1, '--timeout' => 95]);
    echo Artisan::output();
    $state = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $state['worker_seconds'] = microtime(true) - $started;
    file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR));
} elseif ($mode === 'verify') {
    $state = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $completed = 0;
    foreach ($state['keys'] as $key) {
        $result = $cache->store()->get($key);
        $completed += ($result['status'] ?? null) === 'complete' ? 1 : 0;
        $cache->store()->forget($key);
    }
    $priority = $cache->store()->get($state['priority_key']);
    $cache->store()->forget($state['priority_key']);
    if ($completed !== 10 || ! isset($priority['latency_seconds'])) {
        throw new RuntimeException('Synthetic queue probe did not finish all work.');
    }
    $report = ['completed_forecasts' => $completed, 'single_worker_seconds' => round($state['worker_seconds'], 3),
        'priority_job_wait_seconds' => round($priority['latency_seconds'], 3), 'business_rows_written' => 0,
        'scope' => 'Local synthetic histories on dedicated queues; no hosted capacity claim.'];
    file_put_contents(storage_path('framework/testing/forecast-queue-results-20261016.json'), json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    echo json_encode($report, JSON_THROW_ON_ERROR).PHP_EOL;
} else {
    throw new LogicException('Expected dispatch, priority, worker or verify.');
}

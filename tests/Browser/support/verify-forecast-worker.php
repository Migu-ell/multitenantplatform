<?php

declare(strict_types=1);

use App\Actions\Testing\BrowserFixtureManager;
use App\Jobs\ForecastProductDemand;
use App\Models\Tenant;
use App\Services\Forecasting\ForecastCache;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
config(['services.ml_forecasting_enabled' => true, 'services.ml_service_url' => 'http://forecast-verification:8000',
    'services.forecasting.key' => 'synthetic-local-forecast-verification',
    'queue.connections.redis.retry_after' => 960]);
$path = storage_path('framework/testing/forecast-worker-v3-key.json');
$cache = app(ForecastCache::class);
$mode = $argv[1] ?? '';
$scenario = $argv[2] ?? 'normal';
if ($mode === 'dispatch') {
    $history = [];
    $start = new DateTimeImmutable('2025-01-01');
    $days = $scenario === 'partial' ? 56 : 365;
    for ($i = 0; $i < $days; $i++) {
        $history[] = ['date' => $start->modify("+{$i} days")->format('Y-m-d'), 'quantity' => $scenario === 'partial' ? 3 : 4 + ($i % 7) * 2 + ($i % 13 === 0 ? 5 : 0)];
    }
    $key = $cache->key('browser-e2e', 'synthetic-worker-verification', $history, 2);
    file_put_contents($path, json_encode(['key' => $key], JSON_THROW_ON_ERROR));
    $cache->store()->put($key, ['status' => 'pending'], 600);
    tenancy()->initialize(Tenant::query()->findOrFail('browser-e2e'));
    try {
        dispatch((new ForecastProductDemand('browser-e2e', $key, $history, 2))->onQueue('forecasts-verification-20261016'));
    } finally {
        tenancy()->end();
    }
    echo "Synthetic encrypted tenant forecast dispatched to a dedicated verification queue.\n";
} elseif ($mode === 'worker') {
    Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'forecasts-verification-20261016',
        '--once' => true, '--tries' => 1, '--timeout' => 95]);
    echo Artisan::output();
} elseif ($mode === 'verify') {
    $key = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['key'];
    $state = $cache->store()->get($key);
    $cache->store()->forget($key);
    if (($state['status'] ?? '') !== 'complete') {
        throw new RuntimeException('Dedicated forecast worker did not complete.');
    }
    $result = $state['result'];
    $expectedDate = $scenario === 'partial' ? '2025-02-26' : '2026-01-01';
    $winner = $result['winner'];
    $selected = $result['models'][$winner];
    $targetDate = (new DateTimeImmutable($expectedDate))->modify('+1 day')->format('Y-m-d');
    if ($selected['status'] !== 'selected'
        || count($selected['forecasts']) !== 2
        || $selected['forecasts'][0]['date'] !== $expectedDate
        || ForecastProductDemand::tomorrow($result, $targetDate)['date'] !== $targetDate
        || count(array_filter($result['models'], fn (array $model): bool => isset($model['forecasts']))) !== 1) {
        throw new RuntimeException('Forecast origin was not the complete history endpoint.');
    }
    $summary = ['real_queue_worker' => 'passed', 'model_service' => 'passed', 'data' => 'synthetic only',
        'models' => array_keys($result['models']), 'forecast_first_date' => $expectedDate, 'tomorrow_date' => $targetDate,
        'application_sales_written' => 0, 'cache_entry_removed' => true];
    $summary['model_version'] = $result['model_version'];
    $summary['scenario'] = $scenario;
    $summary['statuses'] = array_map(fn ($model) => $model['status'], $result['models']);
    file_put_contents(storage_path('framework/testing/forecast-worker-v3-verification-'.$scenario.'.json'), json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    echo json_encode($summary, JSON_THROW_ON_ERROR).PHP_EOL;
} else {
    throw new RuntimeException('Expected dispatch, worker or verify.');
}

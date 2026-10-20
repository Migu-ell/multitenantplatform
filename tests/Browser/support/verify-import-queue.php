<?php

declare(strict_types=1);

use App\Actions\Imports\ConfirmInventoryImportAction;
use App\Actions\Imports\PrepareInventoryImportAction;
use App\Actions\Testing\BrowserFixtureManager;
use App\Enums\InventoryImportBatchStatus;
use App\Models\InventoryImportBatch;
use App\Models\Product;
use App\Models\StockLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Imports\PrivateInventoryImportStorage;
use App\Support\Imports\InventoryImportQueueConfiguration;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $exception): void {
    report($exception);
    fwrite(STDERR, 'Redis probe failed ('.$exception::class.'). Inspect the private application log.'.PHP_EOL);
    exit(1);
});
app(BrowserFixtureManager::class)->assertSafe();
$mode = $argv[1] ?? 'verify';
if (! in_array($mode, ['dispatch', 'verify'], true)) {
    throw new LogicException('Expected dispatch or verify.');
}
$original = Tenant::query()->findOrFail('browser-e2e');
$second = Tenant::query()->findOrFail('browser-isolation-b');
$fixture = json_decode(File::get(storage_path('framework/testing/browser-isolation-fixture.json')), true, flags: JSON_THROW_ON_ERROR);
if ($second->status !== 'active' || $second->email !== 'owner@browser-isolation-b.test'
    || ! $second->domains()->where('domain', 'browser-isolation-b.localhost')->exists()
    || ($fixture['synthetic'] ?? null) !== true || ($fixture['tenant_id'] ?? null) !== (string) $second->getKey()
    || ($fixture['domain'] ?? null) !== 'browser-isolation-b.localhost'
    || ($fixture['database'] ?? null) !== MySqlTenantIdentifier::databaseNameFor($second)
) {
    throw new LogicException('Expected provisioned synthetic isolation tenant B.');
}
$path = storage_path('framework/testing/p0-redis-import-probe.json');
$baseline = redisProbeSnapshot($original);
$state = File::exists($path) ? json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR) : null;
if ($state === null) {
    if ($mode !== 'dispatch') {
        throw new LogicException('Dispatch the probe before verification.');
    }
    $state = ['tenant_id' => (string) $second->getKey(), 'original_baseline' => $baseline, 'batch_id' => null];
    File::ensureDirectoryExists(dirname($path));
    File::put($path, json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
}
if ($state['tenant_id'] !== (string) $second->getKey() || $state['original_baseline'] !== $baseline) {
    throw new RuntimeException('Original rehearsal differs from the retained Redis-probe baseline.');
}
config()->set('imports.inventory.queue.connection', 'redis');
config()->set('imports.inventory.queue.queue', 'p0-isolation-probe');
config()->set('imports.inventory.queue.threshold_rows', 1);
InventoryImportQueueConfiguration::assertValid();
tenancy()->initialize($second);
try {
    if (DB::connection('tenant')->getDatabaseName() !== 'tenant_browser-isolation-b') {
        throw new LogicException('Unexpected runtime database.');
    }
    $actor = User::query()->where('email', $second->email)->where('role', 'shop_admin')->where('is_active', true)->sole();
    $batch = $state['batch_id'] === null ? null : InventoryImportBatch::query()->findOrFail($state['batch_id']);
    if ($mode === 'dispatch') {
        $source = dirname($path).'/p0-redis-import-probe.csv';
        $csv = "sku,name,price,opening_stock\nP0-REDIS-PROBE-1,Synthetic P0 Redis probe one,10.00,1\nP0-REDIS-PROBE-2,Synthetic P0 Redis probe two,11.00,2\n";
        if (File::exists($source) && File::get($source) !== $csv) {
            throw new RuntimeException('Retained synthetic probe source changed.');
        }
        if (! File::exists($source)) {
            File::put($source, $csv);
        }
        $batch ??= app(PrepareInventoryImportAction::class)->execute(
            new InventoryImportSource($source, basename($source), dirname($path)), basename($source), $actor,
        );
        $state['batch_id'] = (string) $batch->getKey();
        File::put($path, json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
        if ($batch->status !== InventoryImportBatchStatus::Completed) {
            $result = app(ConfirmInventoryImportAction::class)->execute(
                (string) $batch->getKey(), $actor, null, (int) $batch->version, $batch->confirmation_token,
            );
            $batch = $result['batch'];
            if (! $result['queued'] || ! is_string($batch->dispatch_token)
                || Queue::connection('redis')->size('p0-isolation-probe') < 1) {
                throw new RuntimeException('The synthetic import was not dispatched to Redis.');
            }
        }
    }
    if ($batch === null) {
        throw new RuntimeException('Missing retained probe batch.');
    }
    $products = Product::query()->whereIn('sku', ['P0-REDIS-PROBE-1', 'P0-REDIS-PROBE-2'])->orderBy('sku')->get();
    $logs = StockLog::query()->where('inventory_import_batch_id', $batch->getKey())->get();
    if ($mode === 'verify' && ($batch->status !== InventoryImportBatchStatus::Completed
        || (int) $batch->created_rows !== 2 || (int) $batch->confirmer_id !== (int) $actor->getKey()
        || $batch->worker_acknowledged_at === null || $products->count() !== 2 || $logs->count() !== 2
        || $products->pluck('stock')->map(fn ($stock): int => (int) $stock)->all() !== [1, 2]
        || $logs->pluck('product_id')->sort()->values()->all() !== $products->pluck('id')->sort()->values()->all()
        || $logs->contains(fn ($log): bool => (int) $log->action_by !== (int) $actor->getKey())
    )) {
        throw new RuntimeException('Redis worker did not complete exactly two B products and stock logs.');
    }
    $storage = app(PrivateInventoryImportStorage::class);
    if (! hash_equals($batch->source_sha256, hash_file('sha256', $storage->absolutePath($batch->source_path)))) {
        throw new RuntimeException('The private retained source changed.');
    }
    $summary = ['mode' => $mode, 'tenant_id' => (string) $second->getKey(), 'batch_id' => (string) $batch->getKey(),
        'status' => $batch->status->value, 'products' => $products->count(), 'stock_logs' => $logs->count()];
} finally {
    tenancy()->end();
}
if ($state['original_baseline'] !== redisProbeSnapshot($original->fresh())) {
    throw new RuntimeException('Original rehearsal changed during the Redis probe.');
}
echo json_encode([...$summary, 'original_unchanged' => true], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;

function redisProbeSnapshot(Tenant $tenant): array
{
    tenancy()->initialize($tenant);
    try {
        $snapshot = [];
        foreach (['products', 'sales', 'sale_items', 'stock_logs', 'inventory_import_batches', 'categories', 'customers', 'repair_jobs'] as $table) {
            $rows = DB::connection('tenant')->table($table)->orderBy('id')->get()->toArray();
            $snapshot[$table] = ['count' => count($rows), 'sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
        }

        return $snapshot;
    } finally {
        tenancy()->end();
    }
}

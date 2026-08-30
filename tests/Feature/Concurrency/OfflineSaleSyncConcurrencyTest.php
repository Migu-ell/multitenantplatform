<?php

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    ensureTestBackupReaderAccountExists();
});

test('identical concurrent offline operations race on the unique key and replay without double decrementing stock', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        offlineConcurrencyTenantId('replay'),
        offlineConcurrencyDomain('replay'),
    );

    try {
        initializeTestTenant($tenant);
        $product = Product::query()->create(offlineConcurrencyProductAttributes(
            'Offline duplicate operation product',
        ));
        $connection = DB::connection('tenant');
        $connection->beginTransaction();
        Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

        $results = runOfflineConcurrencyWorkers(
            (string) $tenant->getTenantKey(),
            (int) $admin->getKey(),
            (int) $product->getKey(),
            (string) Str::uuid(),
            ['20.00', '20.00'],
        );

        expect($results->where('status', 'success'))->toHaveCount(2)
            ->and($results->where('replayed', false))->toHaveCount(1)
            ->and($results->where('replayed', true))->toHaveCount(1)
            ->and($results->pluck('sale_id')->unique())->toHaveCount(1)
            ->and(Product::query()->findOrFail($product->id)->stock)->toBe(1)
            ->and(Sale::query()->count())->toBe(1)
            ->and(SaleItem::query()->count())->toBe(1)
            ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(1);
    } finally {
        if (isset($connection) && $connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        cleanupProvisionedTestTenants();
    }
});

test('different payloads racing on one offline operation id preserve one sale and report an idempotency conflict', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        offlineConcurrencyTenantId('conflict'),
        offlineConcurrencyDomain('conflict'),
    );

    try {
        initializeTestTenant($tenant);
        $product = Product::query()->create(offlineConcurrencyProductAttributes(
            'Offline conflicting operation product',
        ));
        $connection = DB::connection('tenant');
        $connection->beginTransaction();
        Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

        $results = runOfflineConcurrencyWorkers(
            (string) $tenant->getTenantKey(),
            (int) $admin->getKey(),
            (int) $product->getKey(),
            (string) Str::uuid(),
            ['20.00', '21.00'],
        );

        expect($results->where('status', 'success'))->toHaveCount(1)
            ->and($results->where('status', 'success')->where('replayed', false))->toHaveCount(1)
            ->and($results->where('status', 'conflict'))->toHaveCount(1)
            ->and($results->where('code', 'idempotency_conflict'))->toHaveCount(1)
            ->and(Product::query()->findOrFail($product->id)->stock)->toBe(1)
            ->and(Sale::query()->count())->toBe(1)
            ->and(SaleItem::query()->count())->toBe(1)
            ->and(StockLog::query()->where('action_type', 'sale')->count())->toBe(1);
    } finally {
        if (isset($connection) && $connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        cleanupProvisionedTestTenants();
    }
});

/**
 * @param  list<string>  $amountsPaid
 * @return Collection<int, array<string, mixed>>
 */
function runOfflineConcurrencyWorkers(
    string $tenantId,
    int $cashierId,
    int $productId,
    string $operationId,
    array $amountsPaid,
): Collection {
    $directory = storage_path('framework/testing/offline-sale-race-'.Str::random(12));
    mkdir($directory, 0777, true);
    $gate = $directory.'/go';
    $worker = base_path('tests/Support/ConcurrentOfflineSaleWorker.php');
    $processes = [];

    try {
        foreach ($amountsPaid as $offset => $amountPaid) {
            $index = $offset + 1;
            $ready = $directory."/ready-{$index}";
            $lookupReady = $directory."/lookup-ready-{$index}";
            $result = $directory."/result-{$index}.json";
            $process = new Process([
                PHP_BINARY,
                $worker,
                $tenantId,
                (string) $cashierId,
                (string) $productId,
                $operationId,
                $ready,
                $gate,
                $result,
                $lookupReady,
                $amountPaid,
            ], base_path(), offlineConcurrencyProcessEnvironment(), null, 30);
            $process->start();
            $processes[] = compact('process', 'ready', 'lookupReady', 'result');
        }

        waitForOfflineWorkerFiles($processes, 'ready', 'start gate');
        touch($gate);
        waitForOfflineWorkerFiles($processes, 'lookupReady', 'idempotency lookup');

        DB::connection('tenant')->commit();

        foreach ($processes as $entry) {
            $entry['process']->wait();
        }

        return collect($processes)->map(function (array $entry): array {
            if (! is_file($entry['result'])) {
                throw new RuntimeException(
                    'Offline sale worker produced no result: '.$entry['process']->getErrorOutput(),
                );
            }

            return json_decode(
                file_get_contents($entry['result']),
                true,
                flags: JSON_THROW_ON_ERROR,
            );
        });
    } finally {
        $connection = DB::connection('tenant');
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        foreach ($processes as $entry) {
            if ($entry['process']->isRunning()) {
                $entry['process']->stop();
            }
        }

        foreach (glob($directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}

/**
 * @param  list<array{process: Process, ready: string, lookupReady: string, result: string}>  $processes
 */
function waitForOfflineWorkerFiles(array $processes, string $fileKey, string $checkpoint): void
{
    $deadline = microtime(true) + 15;

    while (! collect($processes)->every(
        fn (array $entry): bool => is_file($entry[$fileKey]),
    )) {
        foreach ($processes as $entry) {
            if (! is_file($entry[$fileKey]) && ! $entry['process']->isRunning()) {
                $diagnostic = is_file($entry['result'])
                    ? file_get_contents($entry['result'])
                    : $entry['process']->getErrorOutput();

                throw new RuntimeException(
                    "Offline sale worker exited before {$checkpoint}: {$diagnostic}",
                );
            }
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException("Offline sale workers did not reach {$checkpoint}.");
        }

        usleep(10_000);
    }
}

/**
 * @return array<string, string>
 */
function offlineConcurrencyProcessEnvironment(): array
{
    return [
        'APP_ENV' => 'testing',
        'APP_KEY' => (string) config('app.key'),
        'DB_DATABASE' => 'testing',
        'DB_URL' => '',
        'CENTRAL_DB_DATABASE' => 'testing',
        'CENTRAL_DB_URL' => '',
        'TENANCY_DATABASE_PREFIX' => 'testing_',
        'DESTRUCTIVE_TENANCY_TESTS_ALLOWED' => 'true',
        'TENANT_RUNTIME_ACCOUNT_HOST' => '%',
    ];
}

function offlineConcurrencyTenantId(string $purpose): string
{
    return 'offline_race_'.$purpose.'_'.Str::lower(Str::random(8));
}

function offlineConcurrencyDomain(string $purpose): string
{
    return 'offline-race-'.$purpose.'-'.Str::lower(Str::random(8)).'.test';
}

function offlineConcurrencyProductAttributes(string $name): array
{
    return [
        'category_id' => null,
        'sku' => Str::slug($name).'-'.Str::lower(Str::random(6)),
        'name' => $name,
        'price' => '10.00',
        'cost' => '5.00',
        'stock' => 2,
        'low_stock_threshold' => 1,
        'uom' => 'piece',
        'alt_uom' => null,
        'alt_factor' => 1,
        'alt_price' => null,
        'is_active' => true,
    ];
}

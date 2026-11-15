<?php

use App\Actions\Imports\CommitInventoryImportAction;
use App\Actions\Imports\ConfirmInventoryImportAction;
use App\Actions\Imports\DispatchInventoryImportAction;
use App\Actions\Imports\PrepareInventoryImportAction;
use App\Enums\InventoryImportBatchStatus;
use App\Enums\InventoryImportDuplicateStrategy;
use App\Exceptions\Imports\InventoryImportException;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Jobs\CommitInventoryImport;
use App\Models\Category;
use App\Models\InventoryImportBatch;
use App\Models\Product;
use App\Models\StockDelivery;
use App\Models\StockDeliveryMovement;
use App\Models\StockLog;
use App\Models\User;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('a prepared canonical batch commits once with attributed opening stock and a private report', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('commit'), inventoryWorkflowDomain('commit'));
    initializeTestTenant($tenant);

    $batch = inventoryWorkflowPrepare($admin, inventoryWorkflowCsv([
        ['SKU-001', 'Ballpen', '19.50', 'Office', '12.00', '15'],
        ['SKU-002', 'Notebook', '49.00', 'office', '30.00', '0'],
    ]));

    expect($batch->status)->toBe(InventoryImportBatchStatus::Ready)
        ->and($batch->source_path)->toStartWith('inventory-imports/'.$batch->id.'/')
        ->and($batch->staged_path)->toBe('inventory-imports/'.$batch->id.'/staged.json')
        ->and(hash_file('sha256', Storage::disk('local')->path($batch->source_path)))
        ->toBe($batch->source_sha256)
        ->and(hash_file('sha256', Storage::disk('local')->path($batch->staged_path)))
        ->toBe($batch->staged_sha256);

    $result = app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $admin);
    $completed = $result['batch'];

    expect($result['queued'])->toBeFalse()
        ->and($completed->status)->toBe(InventoryImportBatchStatus::Completed)
        ->and($completed->created_rows)->toBe(2)
        ->and($completed->updated_rows)->toBe(0)
        ->and($completed->skipped_rows)->toBe(0)
        ->and(Product::query()->count())->toBe(2)
        ->and(Category::query()->count())->toBe(1)
        ->and(StockLog::query()->count())->toBe(1)
        ->and(StockLog::query()->sole()->inventory_import_batch_id)->toBe($batch->id)
        ->and(StockLog::query()->sole()->action_type)->toBe('inventory_import')
        ->and(Storage::disk('local')->exists((string) $completed->report_path))->toBeTrue()
        ->and($completed->report_metadata)->not->toHaveKey('raw_rows');

    $delivery = StockDelivery::query()->sole();
    expect($delivery->product_id)->toBe(Product::query()->where('sku', 'SKU-001')->sole()->id)
        ->and($delivery->source)->toBe('inventory_import')
        ->and($delivery->initial_quantity)->toBe(15)
        ->and($delivery->remaining_quantity)->toBe(15)
        ->and($delivery->received_on)->toBeNull()
        ->and($delivery->expires_on)->toBeNull()
        ->and(StockDeliveryMovement::query()->sole()->stock_log_id)->toBe(StockLog::query()->sole()->id)
        ->and(StockDeliveryMovement::query()->sole()->quantity)->toBe(15);

    $replayed = app(CommitInventoryImportAction::class)->execute((string) $batch->id);

    expect($replayed->status)->toBe(InventoryImportBatchStatus::Completed)
        ->and(Product::query()->count())->toBe(2)
        ->and(StockLog::query()->count())->toBe(1)
        ->and(StockDelivery::query()->count())->toBe(1)
        ->and(StockDeliveryMovement::query()->count())->toBe(1);

    $reportPath = (string) $replayed->report_path;
    $replayed->forceFill([
        'report_disk' => null,
        'report_path' => null,
        'report_metadata' => null,
    ])->save();
    $repaired = app(CommitInventoryImportAction::class)->execute((string) $batch->id);

    expect($repaired->report_path)->toBe($reportPath)
        ->and($repaired->report_metadata['report_sha256'])->toBe(hash_file(
            'sha256',
            Storage::disk('local')->path($reportPath),
        ));
});

test('duplicate strategies fail skip or update without ever changing existing stock', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('duplicates'), inventoryWorkflowDomain('duplicates'));
    initializeTestTenant($tenant);

    $category = Category::query()->create(['name' => 'Existing']);
    $existing = Product::query()->create(inventoryWorkflowProduct([
        'category_id' => $category->id,
        'sku' => 'Case-SKU',
        'name' => 'Original',
        'stock' => 27,
    ]));
    $csv = inventoryWorkflowCsv([
        ['case-sku', 'Replacement', '99.00', 'existing', '44.00', '500'],
    ]);

    $failed = inventoryWorkflowPrepare($admin, $csv, InventoryImportDuplicateStrategy::Fail);
    expect(fn () => app(ConfirmInventoryImportAction::class)->execute((string) $failed->id, $admin))
        ->toThrow(InventoryImportWorkflowException::class, 'One or more SKUs already exist');
    expect($failed->fresh()->status)->toBe(InventoryImportBatchStatus::Failed)
        ->and($existing->fresh()->name)->toBe('Original')
        ->and($existing->fresh()->stock)->toBe(27)
        ->and(StockLog::query()->count())->toBe(0);

    $skipped = inventoryWorkflowPrepare($admin, $csv, InventoryImportDuplicateStrategy::Skip);
    app(ConfirmInventoryImportAction::class)->execute((string) $skipped->id, $admin);
    expect($skipped->fresh()->skipped_rows)->toBe(1)
        ->and($existing->fresh()->name)->toBe('Original')
        ->and($existing->fresh()->stock)->toBe(27)
        ->and(StockLog::query()->count())->toBe(0);

    $updated = inventoryWorkflowPrepare($admin, $csv, InventoryImportDuplicateStrategy::Update);
    app(ConfirmInventoryImportAction::class)->execute((string) $updated->id, $admin);
    expect($updated->fresh()->updated_rows)->toBe(1)
        ->and($existing->fresh()->name)->toBe('Replacement')
        ->and($existing->fresh()->price)->toBe('99.00')
        ->and($existing->fresh()->stock)->toBe(27)
        ->and(Category::query()->count())->toBe(1)
        ->and(StockLog::query()->count())->toBe(0);
});

test('tampered staged data fails closed without partial catalog writes', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('tamper'), inventoryWorkflowDomain('tamper'));
    initializeTestTenant($tenant);

    $batch = inventoryWorkflowPrepare($admin, inventoryWorkflowCsv([
        ['SAFE-1', 'Safe product', '10.00', 'Safe', '5.00', '2'],
    ]));
    file_put_contents(Storage::disk('local')->path($batch->staged_path), '{}');

    expect(fn () => app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $admin))
        ->toThrow(InventoryImportWorkflowException::class, 'integrity check');
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Failed)
        ->and($batch->fresh()->safe_failure_code)->toBe('staged_hash_mismatch')
        ->and(Product::query()->count())->toBe(0)
        ->and(Category::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0);
});

test('within-file validation errors block preparation and all business writes', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('invalid'), inventoryWorkflowDomain('invalid'));
    initializeTestTenant($tenant);

    try {
        inventoryWorkflowPrepare($admin, inventoryWorkflowCsv([
            ['DUP-1', 'First', '10.00', 'Office', '5.00', '2'],
            ['dup-1', 'Second', '20.00', 'Office', '7.00', '3'],
        ]));
        $this->fail('A duplicate SKU within the source was accepted.');
    } catch (InventoryImportWorkflowException $exception) {
        expect($exception->safeCode)->toBe('validation_failed');
    }

    $batch = InventoryImportBatch::query()->sole();
    expect($batch->status)->toBe(InventoryImportBatchStatus::Failed)
        ->and($batch->invalid_rows)->toBe(2)
        ->and($batch->report_metadata['errors'])->each->toHaveKeys(['row', 'field', 'code'])
        ->and(Product::query()->count())->toBe(0)
        ->and(Category::query()->count())->toBe(0);
});

test('CESSNET imports reject blank SKUs and replay the same failed batch without writes', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('cessnet-null'), inventoryWorkflowDomain('cessnet-null'));
    initializeTestTenant($tenant);

    expect(fn () => inventoryWorkflowPrepare(
        $admin,
        inventoryWorkflowCessnetNullSku(),
        InventoryImportDuplicateStrategy::Update,
        'legacy.sql',
    ))->toThrow(InventoryImportException::class, 'malformed');

    $batch = InventoryImportBatch::query()->sole();
    $replayed = inventoryWorkflowPrepare(
        $admin,
        inventoryWorkflowCessnetNullSku(),
        InventoryImportDuplicateStrategy::Update,
        'legacy.sql',
    );

    expect($batch->status)->toBe(InventoryImportBatchStatus::Failed)
        ->and($replayed->is($batch))->toBeTrue()
        ->and(Product::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0);
});

test('large confirmation queues one encrypted unique UUID-only tenant job', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('queue'), inventoryWorkflowDomain('queue'));
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);

    $batch = inventoryWorkflowPrepare($admin, inventoryWorkflowCsv([
        ['QUEUE-1', 'Queued one', '10.00', 'Queue', '5.00', '1'],
        ['QUEUE-2', 'Queued two', '10.00', 'Queue', '5.00', '1'],
    ]));
    $result = app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $admin);

    expect($result['queued'])->toBeTrue()
        ->and($result['batch']->status)->toBe(InventoryImportBatchStatus::Ready)
        ->and(is_a(CommitInventoryImport::class, ShouldBeEncrypted::class, true))->toBeTrue()
        ->and(is_a(CommitInventoryImport::class, ShouldBeUnique::class, true))->toBeTrue();
    Queue::assertPushed(CommitInventoryImport::class, fn (CommitInventoryImport $job): bool => $job->batchId === $batch->id
        && $job->tenantId === $tenant->getTenantKey()
        && $job->attemptToken === $result['batch']->confirmation_token
        && $job->dispatchToken === $result['batch']->dispatch_token
        && $job->attemptVersion === $result['batch']->attempt_version
        && $job->duplicateStrategy === $result['batch']->duplicate_strategy->value
        && $job->uniqueId() === $tenant->getTenantKey().':'.$batch->id.':'.$result['batch']->dispatch_token
        && $job->connection === 'redis'
        && $job->queue === 'tenant'
    );

    $job = Queue::pushed(CommitInventoryImport::class)->first();
    expect($batch->fresh()->dispatch_state)->toBe('dispatching')
        ->and($batch->fresh()->queue_dispatched_at)->toBeNull();
    $job->handle(app(CommitInventoryImportAction::class));
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Completed)
        ->and($batch->fresh()->dispatch_state)->toBe('completed')
        ->and($batch->fresh()->worker_acknowledged_at)->not->toBeNull()
        ->and(Product::query()->count())->toBe(2);
});

test('repeated outbox dispatchers preserve one active delivery token during its lease', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('dispatch-lock'), inventoryWorkflowDomain('dispatch-lock'));
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);

    $batch = inventoryWorkflowPrepare($admin, inventoryWorkflowCsv([
        ['LOCK-1', 'Lock one', '10.00', 'Queue', '5.00', '1'],
        ['LOCK-2', 'Lock two', '11.00', 'Queue', '6.00', '1'],
    ]));
    app(ConfirmInventoryImportAction::class)->execute(
        (string) $batch->id,
        $admin,
        InventoryImportDuplicateStrategy::Fail,
        (int) $batch->version,
        (string) Str::uuid(),
    );
    $claim = $batch->fresh();

    expect(app(DispatchInventoryImportAction::class)->execute((string) $batch->id))->toBeFalse()
        ->and(app(DispatchInventoryImportAction::class)->execute((string) $batch->id))->toBeFalse()
        ->and($batch->fresh()->dispatch_token)->toBe($claim->dispatch_token)
        ->and($batch->fresh()->dispatch_attempts)->toBe(1);
    Queue::assertPushed(CommitInventoryImport::class, 1);
});

test('confirmation locks the selected strategy against stale tabs', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('stale-confirm'), inventoryWorkflowDomain('stale-confirm'));
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);

    $batch = inventoryWorkflowPrepare($admin, inventoryWorkflowCsv([
        ['STALE-1', 'Stale strategy', '10.00', 'Queue', '5.00', '1'],
        ['STALE-2', 'Second row', '11.00', 'Queue', '6.00', '1'],
    ]));
    $version = (int) $batch->version;

    app(ConfirmInventoryImportAction::class)->execute(
        (string) $batch->id,
        $admin,
        InventoryImportDuplicateStrategy::Update,
        $version,
        (string) Str::uuid(),
    );

    expect(fn () => app(ConfirmInventoryImportAction::class)->execute(
        (string) $batch->id,
        $admin,
        InventoryImportDuplicateStrategy::Skip,
        $version,
        (string) Str::uuid(),
    ))->toThrow(InventoryImportWorkflowException::class, 'out of date');

    expect($batch->fresh()->duplicate_strategy)->toBe(InventoryImportDuplicateStrategy::Update)
        ->and($batch->fresh()->queued_at)->not->toBeNull();
    Queue::assertPushed(CommitInventoryImport::class, 1);
});

test('failed queue dispatch preserves its immutable claim for scheduled replay', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('dispatch-replay'), inventoryWorkflowDomain('dispatch-replay'));
    initializeTestTenant($tenant);
    config()->set('imports.inventory.queue.threshold_rows', 1);

    $batch = inventoryWorkflowPrepare($admin, inventoryWorkflowCsv([
        ['DISPATCH-1', 'Dispatch one', '10.00', 'Queue', '5.00', '1'],
        ['DISPATCH-2', 'Dispatch two', '11.00', 'Queue', '6.00', '1'],
    ]));
    Queue::partialMock()->shouldReceive('connection')->once()
        ->andThrow(new RuntimeException('Synthetic queue connection failure.'));

    $result = app(ConfirmInventoryImportAction::class)->execute(
        (string) $batch->id,
        $admin,
        InventoryImportDuplicateStrategy::Fail,
        (int) $batch->version,
        (string) Str::uuid(),
    );

    $claimed = $batch->fresh();
    expect($result['queued'])->toBeTrue()
        ->and($claimed->status)->toBe(InventoryImportBatchStatus::Ready)
        ->and($claimed->confirmed_at)->not->toBeNull()
        ->and($claimed->queued_at)->not->toBeNull()
        ->and($claimed->dispatch_token)->not->toBeNull()
        ->and($claimed->dispatch_state)->toBe('dispatching');

    Queue::fake();
    $claimed->forceFill(['dispatch_lease_expires_at' => now()->subSecond()])->save();
    tenancy()->end();
    $this->artisan('imports:dispatch-pending')->assertSuccessful();
    initializeTestTenant($tenant);

    expect($batch->fresh()->dispatch_state)->toBe('dispatching')
        ->and($batch->fresh()->duplicate_strategy)->toBe(InventoryImportDuplicateStrategy::Fail)
        ->and($batch->fresh()->dispatch_token)->not->toBe($claimed->dispatch_token);
    Queue::assertPushed(CommitInventoryImport::class, fn (CommitInventoryImport $job): bool => $job->attemptToken === $claimed->confirmation_token
        && $job->attemptVersion === $claimed->attempt_version
        && $job->duplicateStrategy === InventoryImportDuplicateStrategy::Fail->value
    );
});

test('the scheduler safely repeats an ambiguous queue handoff with the same claim', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('dispatch-recovery'), inventoryWorkflowDomain('dispatch-recovery'));
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);

    $batch = inventoryWorkflowPrepare($admin, inventoryWorkflowCsv([
        ['RECOVER-1', 'Recover one', '10.00', 'Queue', '5.00', '1'],
        ['RECOVER-2', 'Recover two', '11.00', 'Queue', '6.00', '1'],
    ]));
    app(ConfirmInventoryImportAction::class)->execute(
        (string) $batch->id,
        $admin,
        InventoryImportDuplicateStrategy::Update,
        (int) $batch->version,
        (string) Str::uuid(),
    );
    $claimed = $batch->fresh();
    $firstDispatchToken = $claimed->dispatch_token;
    $claimed->forceFill(['dispatch_lease_expires_at' => now()->subSecond()])->save();
    tenancy()->end();

    $this->artisan('imports:dispatch-pending')->assertSuccessful();

    initializeTestTenant($tenant);
    $secondDispatchToken = $batch->fresh()->dispatch_token;
    expect($secondDispatchToken)->not->toBe($firstDispatchToken)
        ->and($batch->fresh()->attempt_version)->toBe($claimed->attempt_version);
    $batch->fresh()->forceFill([
        'dispatch_state' => 'processing',
        'dispatch_lease_expires_at' => now()->subSecond(),
        'queue_dispatched_at' => now(),
    ])->save();
    tenancy()->end();
    $this->artisan('imports:dispatch-pending')->assertSuccessful();
    initializeTestTenant($tenant);

    expect($batch->fresh()->dispatch_token)->not->toBe($secondDispatchToken);
    Queue::assertPushed(CommitInventoryImport::class, 3);
    $jobs = Queue::pushed(CommitInventoryImport::class);
    expect($jobs->pluck('dispatchToken')->unique())->toHaveCount(3);
    foreach ($jobs as $job) {
        expect($job->attemptToken)->toBe($claimed->confirmation_token)
            ->and($job->attemptVersion)->toBe($claimed->attempt_version)
            ->and($job->duplicateStrategy)->toBe(InventoryImportDuplicateStrategy::Update->value);
    }
});

test('a stale queue failure callback cannot overwrite a newer claim or completed result', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('stale-callback'), inventoryWorkflowDomain('stale-callback'));
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);

    $batch = inventoryWorkflowPrepare($admin, inventoryWorkflowCsv([
        ['CALLBACK-1', 'Callback one', '10.00', 'Queue', '5.00', '1'],
        ['CALLBACK-2', 'Callback two', '11.00', 'Queue', '6.00', '1'],
    ]));
    app(ConfirmInventoryImportAction::class)->execute(
        (string) $batch->id,
        $admin,
        InventoryImportDuplicateStrategy::Update,
        (int) $batch->version,
        (string) Str::uuid(),
    );
    $staleJob = Queue::pushed(CommitInventoryImport::class)->first();
    $newVersion = (int) $batch->fresh()->version + 1;
    $batch->fresh()->forceFill([
        'dispatch_token' => (string) Str::uuid(),
        'attempt_version' => $newVersion,
        'duplicate_strategy' => InventoryImportDuplicateStrategy::Skip,
        'version' => $newVersion,
        'safe_failure_code' => null,
    ])->save();

    $staleJob->failed(new RuntimeException('Synthetic stale failure.'));
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Ready)
        ->and($batch->fresh()->duplicate_strategy)->toBe(InventoryImportDuplicateStrategy::Skip)
        ->and($batch->fresh()->safe_failure_code)->toBeNull();

    $batch->fresh()->forceFill([
        'status' => InventoryImportBatchStatus::Completed,
        'completed_at' => now(),
    ])->save();
    $staleJob->failed(new RuntimeException('Synthetic late callback.'));

    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Completed)
        ->and($batch->fresh()->safe_failure_code)->toBeNull();
});

test('the current queue failure callback terminalizes its exact attempt once', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('current-callback'), inventoryWorkflowDomain('current-callback'));
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);

    $batch = inventoryWorkflowPrepare($admin, inventoryWorkflowCsv([
        ['CURRENT-1', 'Current one', '10.00', 'Queue', '5.00', '1'],
        ['CURRENT-2', 'Current two', '11.00', 'Queue', '6.00', '1'],
    ]));
    app(ConfirmInventoryImportAction::class)->execute(
        (string) $batch->id,
        $admin,
        InventoryImportDuplicateStrategy::Fail,
        (int) $batch->version,
        (string) Str::uuid(),
    );
    $job = Queue::pushed(CommitInventoryImport::class)->first();

    $job->failed(new RuntimeException('Synthetic current failure.'));
    $job->failed(new RuntimeException('Synthetic repeated failure.'));

    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Failed)
        ->and($batch->fresh()->dispatch_state)->toBe('failed')
        ->and($batch->fresh()->safe_failure_code)->toBe('import_failed')
        ->and($batch->fresh()->report_metadata['status'])->toBe('failed')
        ->and(Product::query()->count())->toBe(0);
});

test('catalog indexes reject case-insensitive duplicates while allowing multiple null SKUs', function (): void {
    [$tenant] = provisionTestTenant(inventoryWorkflowTenantId('indexes'), inventoryWorkflowDomain('indexes'));
    initializeTestTenant($tenant);

    Product::query()->create(inventoryWorkflowProduct(['sku' => null, 'name' => 'Null one']));
    Product::query()->create(inventoryWorkflowProduct(['sku' => null, 'name' => 'Null two']));
    Product::query()->create(inventoryWorkflowProduct(['sku' => 'UNIQUE-1', 'name' => 'Unique one']));
    Category::query()->create(['name' => 'Office']);

    expect(Product::query()->whereNull('sku')->count())->toBe(2)
        ->and(fn () => Product::query()->create(inventoryWorkflowProduct([
            'sku' => 'unique-1',
            'name' => 'Duplicate SKU',
        ])))->toThrow(QueryException::class)
        ->and(fn () => Category::query()->create(['name' => 'office']))->toThrow(QueryException::class);
});

test('the catalog identity migration fails closed when normalized duplicates pre-exist', function (): void {
    [$tenant] = provisionTestTenant(inventoryWorkflowTenantId('preflight'), inventoryWorkflowDomain('preflight'));
    initializeTestTenant($tenant);

    $connectionName = 'tenant_migration';
    $originalConfiguration = config("database.connections.{$connectionName}");
    $originalDefault = DB::getDefaultConnection();
    $configuration = $originalConfiguration;
    unset($configuration['url']);
    $configuration['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);
    config()->set("database.connections.{$connectionName}", $configuration);
    DB::purge($connectionName);
    DB::setDefaultConnection($connectionName);

    try {
        DB::connection($connectionName)->statement('ALTER TABLE products DROP INDEX products_sku_unique');
        DB::connection($connectionName)->statement('ALTER TABLE categories DROP INDEX categories_name_unique');
        DB::connection($connectionName)->table('products')->insert([
            inventoryWorkflowProduct(['sku' => 'PREFLIGHT', 'name' => 'First']) + ['created_at' => now(), 'updated_at' => now()],
            inventoryWorkflowProduct(['sku' => 'preflight', 'name' => 'Second']) + ['created_at' => now(), 'updated_at' => now()],
        ]);

        $migration = require database_path('migrations/tenant/2026_08_14_000010_enforce_unique_inventory_catalog_identity.php');

        expect(fn () => $migration->up())->toThrow(
            RuntimeException::class,
            'normalized duplicate SKUs or category names',
        );
    } finally {
        DB::setDefaultConnection($originalDefault);
        DB::purge($connectionName);
        config()->set("database.connections.{$connectionName}", $originalConfiguration);
    }
});

test('the catalog identity migration resumes after a partial MySQL DDL application', function (): void {
    [$tenant] = provisionTestTenant(inventoryWorkflowTenantId('partial-index'), inventoryWorkflowDomain('partial-index'));
    initializeTestTenant($tenant);

    $connectionName = 'tenant_migration';
    $originalConfiguration = config("database.connections.{$connectionName}");
    $originalDefault = DB::getDefaultConnection();
    $configuration = $originalConfiguration;
    unset($configuration['url']);
    $configuration['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);
    config()->set("database.connections.{$connectionName}", $configuration);
    DB::purge($connectionName);
    DB::setDefaultConnection($connectionName);

    try {
        DB::connection($connectionName)->statement('ALTER TABLE categories DROP INDEX categories_name_unique');
        $migration = require database_path('migrations/tenant/2026_08_14_000010_enforce_unique_inventory_catalog_identity.php');

        $migration->up();
        $migration->up();

        $productIndex = DB::connection($connectionName)->select(
            'SELECT COUNT(*) AS aggregate FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            ['products', 'products_sku_unique'],
        );
        $categoryIndex = DB::connection($connectionName)->select(
            'SELECT COUNT(*) AS aggregate FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            ['categories', 'categories_name_unique'],
        );

        expect((int) $productIndex[0]->aggregate)->toBe(1)
            ->and((int) $categoryIndex[0]->aggregate)->toBe(1);
    } finally {
        DB::setDefaultConnection($originalDefault);
        DB::purge($connectionName);
        config()->set("database.connections.{$connectionName}", $originalConfiguration);
    }
});

test('two concurrent deliveries of one confirmation commit one inventory result', function (): void {
    [$tenant, $admin] = provisionTestTenant(inventoryWorkflowTenantId('race'), inventoryWorkflowDomain('race'));

    if (DB::connection('central')->getPdo()->inTransaction()) {
        DB::connection('central')->commit();
    }

    initializeTestTenant($tenant);
    $batch = inventoryWorkflowPrepare($admin, inventoryWorkflowCsv([
        ['RACE-1', 'Race product', '10.00', 'Race', '5.00', '4'],
    ]));
    tenancy()->end();

    $directory = storage_path('framework/testing/import-race-'.Str::random(12));
    mkdir($directory, 0777, true);
    $gate = $directory.'/go';
    $worker = base_path('tests/Support/ConcurrentInventoryImportWorker.php');
    $confirmationToken = (string) Str::uuid();
    $processes = [];

    try {
        foreach ([1, 2] as $index) {
            $ready = $directory."/ready-{$index}";
            $result = $directory."/result-{$index}.json";
            $process = new Process([
                PHP_BINARY,
                $worker,
                (string) $tenant->id,
                (string) $batch->id,
                $ready,
                $gate,
                $result,
                $confirmationToken,
            ], base_path(), [
                'APP_ENV' => 'testing',
                'APP_KEY' => (string) config('app.key'),
                'DB_DATABASE' => 'testing',
                'DB_URL' => '',
                'CENTRAL_DB_DATABASE' => 'testing',
                'CENTRAL_DB_URL' => '',
                'TENANCY_DATABASE_PREFIX' => 'testing_',
                'DESTRUCTIVE_TENANCY_TESTS_ALLOWED' => 'true',
                'TENANT_RUNTIME_ACCOUNT_HOST' => '%',
            ], null, 30);
            $process->start();
            $processes[] = compact('process', 'ready', 'result');
        }

        $deadline = microtime(true) + 15;
        while (! collect($processes)->every(fn (array $item): bool => is_file($item['ready']))) {
            if (microtime(true) >= $deadline) {
                $this->fail('Concurrent inventory workers did not reach the gate.');
            }
            usleep(10_000);
        }

        touch($gate);
        foreach ($processes as $item) {
            $item['process']->wait();
        }

        $results = collect($processes)->map(fn (array $item): array => json_decode(
            (string) file_get_contents($item['result']),
            true,
            flags: JSON_THROW_ON_ERROR,
        ));

        expect($results->where('status', 'success'), $results->toJson())->toHaveCount(2)
            ->and($results->where('batch_status', 'completed'))->toHaveCount(2);

        initializeTestTenant($tenant);
        expect(Product::query()->where('sku', 'RACE-1')->count())->toBe(1)
            ->and(StockLog::query()->where('inventory_import_batch_id', $batch->id)->count())->toBe(1)
            ->and(InventoryImportBatch::query()->findOrFail($batch->id)->status)
            ->toBe(InventoryImportBatchStatus::Completed);
    } finally {
        foreach ($processes as $item) {
            if ($item['process']->isRunning()) {
                $item['process']->stop();
            }
        }
        foreach (glob($directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
});

function inventoryWorkflowPrepare(
    User $admin,
    string $contents,
    InventoryImportDuplicateStrategy $strategy = InventoryImportDuplicateStrategy::Fail,
    string $filename = 'inventory.csv',
): InventoryImportBatch {
    $incoming = 'incoming/'.Str::uuid().'/'.$filename;
    Storage::disk('local')->put($incoming, $contents);
    $source = new InventoryImportSource(
        Storage::disk('local')->path($incoming),
        $filename,
        Storage::disk('local')->path(''),
    );

    return app(PrepareInventoryImportAction::class)->execute($source, $filename, $admin, $strategy);
}

/** @param list<array{0:string,1:string,2:string,3:string,4:string,5:string}> $rows */
function inventoryWorkflowCsv(array $rows): string
{
    $lines = ['sku,name,price,category,cost,opening_stock'];
    foreach ($rows as $row) {
        $lines[] = implode(',', array_map(
            static fn (string $cell): string => '"'.str_replace('"', '""', $cell).'"',
            $row,
        ));
    }

    return implode("\n", $lines)."\n";
}

function inventoryWorkflowCessnetNullSku(): string
{
    return <<<'SQL'
CREATE TABLE IF NOT EXISTS "categories" (
    "id" INTEGER,
    "name" TEXT NOT NULL UNIQUE,
    PRIMARY KEY("id" AUTOINCREMENT)
);
CREATE TABLE IF NOT EXISTS "products" (
    "id" INTEGER,
    "sku" TEXT UNIQUE,
    "name" TEXT,
    "price" REAL,
    "stock" INTEGER,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "category" TEXT,
    "uom" TEXT,
    "alt_uom" TEXT DEFAULT NULL,
    "alt_factor" REAL DEFAULT 1,
    "alt_price" REAL DEFAULT NULL,
    "cost" REAL DEFAULT 0,
    "critical_stock" REAL DEFAULT 10,
    PRIMARY KEY("id" AUTOINCREMENT)
);
INSERT INTO "products" VALUES (42,NULL,'Legacy unnamed item',19.99,3,'2026-08-01 10:00:00',NULL,'piece',NULL,1.0,NULL,12.34,2.0);
SQL;
}

/** @return array<string, mixed> */
function inventoryWorkflowProduct(array $overrides = []): array
{
    return array_replace([
        'category_id' => null,
        'sku' => 'SKU-'.Str::upper(Str::random(8)),
        'name' => 'Synthetic product',
        'price' => '10.00',
        'cost' => '5.00',
        'stock' => 0,
        'low_stock_threshold' => 1,
        'uom' => 'piece',
        'alt_uom' => null,
        'alt_factor' => '1.00',
        'alt_price' => null,
        'is_active' => true,
    ], $overrides);
}

function inventoryWorkflowTenantId(string $purpose): string
{
    return 'inventory_workflow_'.$purpose.'_'.Str::lower(Str::random(8));
}

function inventoryWorkflowDomain(string $purpose): string
{
    return 'inventory-workflow-'.$purpose.'-'.Str::lower(Str::random(8)).'.test';
}

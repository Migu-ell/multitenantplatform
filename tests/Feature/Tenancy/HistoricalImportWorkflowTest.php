<?php

use App\Actions\Forecasting\BuildProductHistory;
use App\Actions\HistoricalImports\CommitHistoricalImportAction;
use App\Actions\HistoricalImports\ConfirmHistoricalImportAction;
use App\Actions\HistoricalImports\PrepareHistoricalImportAction;
use App\Actions\HistoricalImports\UploadHistoricalImportAction;
use App\Jobs\CommitHistoricalImport;
use App\Models\Customer;
use App\Models\HistoricalImportBatch;
use App\Models\HistoricalImportRecord;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\HistoricalImports\PrivateHistoricalImportStorage;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('imports.history.enabled', true);
});

test('synthetic past sales preserve UTC occurrence and current stock and skip exact replays', function (): void {
    [$tenant, $admin] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($tenant);
    $product = Product::query()->create([
        'sku' => 'HIST-1', 'name' => 'Current item', 'price' => '99.00',
        'cost' => '50.00', 'stock' => 17, 'low_stock_threshold' => 2,
    ]);
    $first = historyPrepare($admin, historySalesCsv());
    expect($first->preview['error_count'])->toBe(0);
    $result = app(ConfirmHistoricalImportAction::class)->execute(
        $first, $admin, (int) $first->version, $first->confirmation_token,
    );
    expect($result['queued'])->toBeFalse()
        ->and($result['batch']->status)->toBe('completed')
        ->and($result['batch']->created_count)->toBe(1)
        ->and(Sale::query()->count())->toBe(1)
        ->and(SaleItem::query()->count())->toBe(1)
        ->and($product->fresh()->stock)->toBe(17)
        ->and(Sale::query()->sole()->occurred_at->format('Y-m-d H:i:s'))->toBe('2026-01-01 00:00:00')
        ->and(Sale::query()->sole()->total_amount)->toBe('20.00');

    $replay = historyPrepare($admin, historySalesCsv());
    $again = app(ConfirmHistoricalImportAction::class)->execute(
        $replay, $admin, (int) $replay->version, $replay->confirmation_token,
    );
    expect($again['batch']->created_count)->toBe(0)
        ->and($again['batch']->skipped_count)->toBe(1)
        ->and(Sale::query()->count())->toBe(1)
        ->and(SaleItem::query()->count())->toBe(1)
        ->and(HistoricalImportRecord::query()->count())->toBe(1);
});

test('conflicting replay rolls back the whole batch and changed stage or revoked confirmer cannot commit', function (): void {
    [$tenant, $admin] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($tenant);
    Product::query()->create([
        'sku' => 'HIST-1', 'name' => 'Current item', 'price' => '99.00',
        'cost' => '50.00', 'stock' => 17, 'low_stock_threshold' => 2,
    ]);
    $first = historyPrepare($admin, historySalesCsv());
    app(ConfirmHistoricalImportAction::class)->execute($first, $admin, (int) $first->version, $first->confirmation_token);
    $conflict = historyPrepare($admin, str_replace('20.00', '21.00', historySalesCsv()));
    expect($conflict->preview['error_count'])->toBeGreaterThan(0)
        ->and($conflict->preview['conflicting_records'])->toBe(1);
    expect(fn () => app(ConfirmHistoricalImportAction::class)->execute(
        $conflict, $admin, (int) $conflict->version, $conflict->confirmation_token,
    ))->toThrow(RuntimeException::class);
    expect($conflict->fresh()->status)->toBe('ready')
        ->and(Sale::query()->count())->toBe(1);

    $racing = historyPrepare($admin, str_replace(['S-1', 'L-1'], ['S-RACE', 'L-RACE'], historySalesCsv()));
    $winner = historyPrepare($admin, str_replace(['S-1', 'L-1', '20.00'], ['S-RACE', 'L-RACE', '21.00'], historySalesCsv()));
    app(ConfirmHistoricalImportAction::class)->execute($winner, $admin, (int) $winner->version, $winner->confirmation_token);
    expect(fn () => app(ConfirmHistoricalImportAction::class)->execute(
        $racing, $admin, (int) $racing->version, $racing->confirmation_token,
    ))->toThrow(RuntimeException::class);
    expect($racing->fresh()->status)->toBe('failed')
        ->and(Sale::query()->count())->toBe(2);

    $tampered = historyPrepare($admin, str_replace('S-1', 'S-2', historySalesCsv()));
    file_put_contents(app(PrivateHistoricalImportStorage::class)->absolutePath($tampered->staged_path), '{}');
    expect(fn () => app(ConfirmHistoricalImportAction::class)->execute(
        $tampered, $admin, (int) $tampered->version, $tampered->confirmation_token,
    ))->toThrow(RuntimeException::class);
    expect(Sale::query()->count())->toBe(2);

    Queue::fake();
    config()->set('imports.history.queue_threshold_records', 0);
    $queued = historyPrepare($admin, str_replace('S-1', 'S-3', historySalesCsv()));
    app(ConfirmHistoricalImportAction::class)->execute($queued, $admin, (int) $queued->version, $queued->confirmation_token);
    $job = Queue::pushed(CommitHistoricalImport::class)->sole();
    $admin->update(['is_active' => false]);
    expect(fn () => $job->handle(app(CommitHistoricalImportAction::class)))->toThrow(RuntimeException::class);
    expect(Sale::query()->count())->toBe(2);
});

test('history routes reject cashiers and cross-host sessions while matching shop IDs and SKUs stay isolated', function (): void {
    [$a, $adminA] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($a);
    $productA = Product::query()->create(['sku' => 'HIST-1', 'name' => 'A item', 'price' => '20.00', 'cost' => '1.00', 'stock' => 9]);
    $cashier = User::factory()->create(['role' => 'cashier', 'is_active' => true]);
    $batchA = historyPrepare($adminA, historySalesCsv());
    tenancy()->end();
    [$b, $adminB] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($b);
    $productB = Product::query()->create(['sku' => 'HIST-1', 'name' => 'B item', 'price' => '20.00', 'cost' => '1.00', 'stock' => 13]);
    expect($productA->id)->toBe($productB->id)->and($adminA->id)->toBe($adminB->id);
    $batchB = historyPrepare($adminB, str_replace('S-1', 'B-1', historySalesCsv()));
    tenancy()->end();

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $a->id])
        ->get(historyUrl($a, '/history-imports'))->assertForbidden();
    $this->actingAs($adminA, 'web')->withSession(['tenant_context_id' => $a->id])
        ->get(historyUrl($b, '/history-imports'))->assertForbidden();
    $this->actingAs($adminA, 'web')->withSession(['tenant_context_id' => $a->id])
        ->get(historyUrl($a, '/history-imports/'.$batchB->id))->assertNotFound();
    $this->actingAs($adminA, 'web')->withSession(['tenant_context_id' => $a->id])
        ->get(historyUrl($a, '/history-imports/'.$batchA->id))->assertOk();

    initializeTestTenant($a);
    app(ConfirmHistoricalImportAction::class)->execute($batchA->fresh(), $adminA, (int) $batchA->version, $batchA->confirmation_token);
    expect(Sale::query()->count())->toBe(1)
        ->and($productA->fresh()->stock)->toBe(9);
    initializeTestTenant($b);
    expect(Sale::query()->count())->toBe(0)
        ->and($productB->fresh()->stock)->toBe(13)
        ->and($batchB->fresh()->status)->toBe('ready');
});

test('past sales provide dated native history for forecasts without changing current stock', function (): void {
    [$tenant, $admin] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($tenant);
    $product = Product::query()->create(['sku' => 'HIST-1', 'name' => 'Forecast item', 'price' => '20.00', 'cost' => '1.00', 'stock' => 17]);
    $csv = "source_id,line_id,sold_at,sku,quantity,unit_price,line_total,subtotal,discount,tax,labor,total,paid,change,payment_method\n";
    $start = CarbonImmutable::now('Asia/Manila')->startOfDay()->subDays(72);
    for ($day = 0; $day < 72; $day++) {
        $date = $start->addDays($day)->setTime(8, 0)->format('Y-m-d H:i:s');
        $csv .= "S-{$day},L-{$day},{$date},HIST-1,1,20.00,20.00,20.00,0.00,0.00,0.00,20.00,20.00,0.00,cash\n";
    }
    $batch = historyPrepare($admin, $csv);
    expect($batch->preview['record_count'])->toBe(72)->and($batch->preview['error_count'])->toBe(0);
    app(ConfirmHistoricalImportAction::class)->execute($batch, $admin, (int) $batch->version, $batch->confirmation_token);
    $history = app(BuildProductHistory::class)->execute((string) $product->id);
    expect(Sale::query()->count())->toBe(72)
        ->and(count($history))->toBe(72)
        ->and($history[0])->toBe(['date' => $start->toDateString(), 'quantity' => 1.0])
        ->and($history[71])->toBe(['date' => $start->addDays(71)->toDateString(), 'quantity' => 1.0])
        ->and($product->fresh()->stock)->toBe(17);
});

test('repair history binds existing technician and customer without creating identities', function (): void {
    [$tenant, $admin] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($tenant);
    $technician = User::factory()->create(['role' => 'technician', 'is_active' => true, 'email' => 'history-tech@example.test']);
    $customer = Customer::query()->create(['name' => 'History customer', 'email' => 'history-customer@example.test']);
    $usersBefore = User::query()->count();
    $file = UploadedFile::fake()->createWithContent('repairs.csv', "source_id,device,issue_description,technician_email,status,created_at,completed_at,customer_email\nR-1,Synthetic device,Screen,history-tech@example.test,completed,2026-01-01 08:00:00,2026-01-02 09:00:00,history-customer@example.test\n");
    $batch = app(UploadHistoricalImportAction::class)->execute($file, $admin, [
        'kind' => 'repairs', 'source_system' => 'synthetic-test', 'timezone' => 'Asia/Manila',
    ]);
    $batch = app(PrepareHistoricalImportAction::class)->execute($batch, [], null, (int) $batch->version);
    expect($batch->preview['error_count'])->toBe(0);
    app(ConfirmHistoricalImportAction::class)->execute($batch, $admin, (int) $batch->version, $batch->confirmation_token);
    $repair = RepairJob::query()->sole();
    expect($repair->technician_id)->toBe($technician->id)
        ->and($repair->customer_id)->toBe($customer->id)
        ->and($repair->created_at->format('Y-m-d H:i:s'))->toBe('2026-01-01 00:00:00')
        ->and(User::query()->count())->toBe($usersBefore);
});

test('fixed SQL imports past sales and only missing catalog stock without copying old staff', function (): void {
    [$tenant, $admin] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($tenant);
    $existing = Product::query()->create(['sku' => 'SKU-A', 'name' => 'Current A', 'price' => '30.00', 'cost' => '5.00', 'stock' => 4]);
    $usersBefore = User::query()->count();
    $file = UploadedFile::fake()->createWithContent('cessnet.txt', historySql());
    $batch = app(UploadHistoricalImportAction::class)->execute($file, $admin, [
        'kind' => 'sales', 'source_system' => 'cessnet', 'timezone' => 'Asia/Manila', 'include_inventory' => true,
    ]);
    $batch = app(PrepareHistoricalImportAction::class)->execute($batch, [], null, (int) $batch->version);
    expect($batch->preview['error_count'])->toBe(0)->and($batch->preview['new_products'])->toBe(1);
    app(ConfirmHistoricalImportAction::class)->execute($batch, $admin, (int) $batch->version, $batch->confirmation_token);
    expect($existing->fresh()->stock)->toBe(4)
        ->and($existing->fresh()->name)->toBe('Current A')
        ->and(Product::query()->where('sku', 'SKU-B')->sole()->stock)->toBe(7)
        ->and(Sale::query()->sole()->occurred_at->format('Y-m-d H:i:s'))->toBe('2026-08-01 04:00:00')
        ->and(SaleItem::query()->sole()->product_id)->toBe($existing->id)
        ->and(HistoricalImportRecord::query()->sole()->metadata['source_cashier_name'])->toBe('Old cashier')
        ->and(User::query()->count())->toBe($usersBefore);
});

test('confirmation requires the issued token and version and refuses a missing product at commit', function (): void {
    [$tenant, $admin] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($tenant);
    $product = Product::query()->create(['sku' => 'HIST-1', 'name' => 'Current item', 'price' => '20.00', 'cost' => '1.00', 'stock' => 8]);
    $batch = historyPrepare($admin, historySalesCsv());
    expect(fn () => app(ConfirmHistoricalImportAction::class)->execute($batch, $admin, (int) $batch->version, (string) Str::uuid()))
        ->toThrow(RuntimeException::class);
    expect(fn () => app(ConfirmHistoricalImportAction::class)->execute($batch, $admin, (int) $batch->version + 1, $batch->confirmation_token))
        ->toThrow(RuntimeException::class);
    $product->delete();
    expect(fn () => app(ConfirmHistoricalImportAction::class)->execute(
        $batch, $admin, (int) $batch->version, $batch->confirmation_token,
    ))->toThrow(RuntimeException::class);
    expect(SaleItem::query()->count())->toBe(0)
        ->and(Sale::query()->count())->toBe(0)
        ->and($batch->fresh()->status)->toBe('failed');
});

test('queued history job carries only identifiers and rejects a wrong tenant context', function (): void {
    [$a, $admin] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($a);
    Product::query()->create(['sku' => 'HIST-1', 'name' => 'Current item', 'price' => '20.00', 'cost' => '1.00', 'stock' => 8]);
    Queue::fake();
    config()->set('imports.history.queue_threshold_records', 0);
    $batch = historyPrepare($admin, historySalesCsv());
    app(ConfirmHistoricalImportAction::class)->execute($batch, $admin, (int) $batch->version, $batch->confirmation_token);
    $job = Queue::pushed(CommitHistoricalImport::class)->sole();
    expect($job->tenantId)->toBe($a->id)
        ->and($job->batchId)->toBe($batch->id)
        ->and($job->dispatchToken)->toBe($batch->confirmation_token);
    tenancy()->end();
    [$b] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($b);
    expect(fn () => $job->handle(app(CommitHistoricalImportAction::class)))->toThrow(RuntimeException::class);
    expect(Sale::query()->count())->toBe(0);
    initializeTestTenant($a);
    $job->handle(app(CommitHistoricalImportAction::class));
    expect(Sale::query()->count())->toBe(1)->and(SaleItem::query()->count())->toBe(1)
        ->and($batch->fresh()->status)->toBe('completed');
});

test('private file purge reaches eligible batches after one hundred retained metadata rows', function (): void {
    [$tenant, $admin] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($tenant);
    for ($index = 0; $index < 100; $index++) {
        $batch = HistoricalImportBatch::query()->create([
            'actor_id' => $admin->id, 'kind' => 'sales', 'format' => 'csv',
            'source_system' => 'synthetic-test', 'timezone' => 'Asia/Manila',
            'source_sha256' => str_repeat('a', 64), 'status' => 'completed',
            'expires_at' => now()->subDays(3),
        ]);
        DB::connection('tenant')->table('historical_import_batches')->where('id', $batch->id)
            ->update(['updated_at' => now()->subDays(3)]);
    }
    $last = HistoricalImportBatch::query()->create([
        'actor_id' => $admin->id, 'kind' => 'sales', 'format' => 'csv',
        'source_system' => 'synthetic-test', 'timezone' => 'Asia/Manila',
        'source_sha256' => str_repeat('a', 64), 'status' => 'completed',
        'expires_at' => now()->subDays(3),
    ]);
    $storage = app(PrivateHistoricalImportStorage::class);
    $path = $storage->sourcePath($last->id, 'csv');
    $storage->put($path, 'synthetic');
    $last->forceFill(['source_path' => $path])->save();
    DB::connection('tenant')->table('historical_import_batches')->where('id', $last->id)
        ->update(['updated_at' => now()->subDays(3)]);
    tenancy()->end();
    expect(Artisan::call('history-imports:purge'))->toBe(0);
    initializeTestTenant($tenant);
    expect($last->fresh()->source_path)->toBeNull()
        ->and(is_file($storage->absolutePath($path)))->toBeFalse();
});

test('a failed private deletion preserves purge paths for a later retry', function (): void {
    [$tenant, $admin] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($tenant);
    $storage = app(PrivateHistoricalImportStorage::class);
    $batch = new HistoricalImportBatch([
        'actor_id' => $admin->id, 'kind' => 'sales', 'format' => 'csv', 'source_system' => 'synthetic-purge',
        'timezone' => 'Asia/Manila', 'status' => 'uploaded', 'source_sha256' => str_repeat('a', 64),
        'expires_at' => now()->subHour(),
    ]);
    $batch->id = (string) Str::uuid();
    $path = $storage->sourcePath($batch->id, 'csv');
    $storage->put($path, 'synthetic');
    $batch->source_path = $path;
    $batch->save();
    $root = $storage->root();
    $absolute = $storage->absolutePath($path);
    tenancy()->end();
    $originalManager = Storage::getFacadeRoot();
    $failedDisk = Mockery::mock(FilesystemAdapter::class);
    $failedDisk->shouldReceive('path')->with('')->andReturn($root);
    $failedDisk->shouldReceive('delete')->with($path)->once()->andReturnFalse();
    Storage::partialMock()->shouldReceive('disk')->with('local')->andReturn($failedDisk);
    try {
        expect(Artisan::call('history-imports:purge'))->toBe(1);
    } finally {
        Storage::swap($originalManager);
    }
    initializeTestTenant($tenant);
    expect($batch->fresh()->source_path)->toBe($path)
        ->and($batch->fresh()->status)->toBe('uploaded')
        ->and(is_file($absolute))->toBeTrue();
});

test('HTTP mapping preserves an explicitly excluded optional source column', function (): void {
    [$tenant, $admin] = provisionTestTenant(historyTenantId(), historyDomain());
    initializeTestTenant($tenant);
    Product::query()->create(['sku' => 'HIST-1', 'name' => 'Mapped item', 'price' => '20.00', 'cost' => '1.00', 'stock' => 17]);
    $file = UploadedFile::fake()->createWithContent('history.csv', str_replace('0.00,20.00,20.00,0.00,cash', 'invalid,20.00,20.00,0.00,cash', historySalesCsv()));
    $batch = app(UploadHistoricalImportAction::class)->execute($file, $admin, [
        'kind' => 'sales', 'source_system' => 'synthetic-mapping', 'timezone' => 'Asia/Manila',
    ]);
    $batch = $batch->fresh();
    tenancy()->end();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->post(historyUrl($tenant, '/history-imports/'.$batch->id.'/prepare'), [
            'batch_version' => $batch->version, 'mapping' => ['labor' => ''],
        ])->assertRedirect(historyUrl($tenant, '/history-imports/'.$batch->id));
    initializeTestTenant($tenant);
    expect($batch->fresh()->mapping['labor'])->toBe('')
        ->and($batch->fresh()->preview['error_count'])->toBe(0)
        ->and(Sale::query()->count())->toBe(0);
});

function historySql(): string
{
    $schemas = [
        'categories' => ['id', 'name'],
        'products' => ['id', 'sku', 'name', 'price', 'stock', 'created_at', 'category', 'uom', 'alt_uom', 'alt_factor', 'alt_price', 'cost', 'critical_stock'],
        'sales' => ['id', 'total', 'seller', 'amount_paid', 'vat_amount', 'created_at', 'subtotal', 'discount_pct', 'discount_amount', 'subtotal_after_discount', 'vat', 'paid', 'change_amount', 'vat_enabled'],
        'sales_items' => ['id', 'sale_id', 'product_id', 'sku', 'name', 'qty', 'price', 'line_total', 'uom', 'unit_price'],
    ];
    $sql = "BEGIN TRANSACTION;\n";
    foreach ($schemas as $name => $columns) {
        $sql .= 'CREATE TABLE "'.$name.'" ('."\n".implode(",\n", array_map(
            static fn (string $column): string => '"'.$column.'" TEXT', $columns,
        ))."\n);\n";
    }

    return $sql."INSERT INTO \"categories\" VALUES (1,'Parts');\n"
        ."INSERT INTO \"products\" VALUES (1,'SKU-A','Old A',10,10,'2026-01-01','Parts','piece',NULL,1,NULL,5,1);\n"
        ."INSERT INTO \"products\" VALUES (2,'SKU-B','New B',12,7,'2026-01-01','Parts','piece',NULL,1,NULL,6,1);\n"
        ."INSERT INTO \"sales\" VALUES (1,19,'Old cashier',0,1,'2026-08-01 12:00:00',20,10,2,18,1,20,1,1);\n"
        ."INSERT INTO \"sales_items\" VALUES (1,1,1,'SKU-A','Old A',2,10,20,'piece',10);\nCOMMIT;\n";
}

function historyUrl($tenant, string $path): string
{
    return 'http://'.$tenant->domains->first()->domain.$path;
}

function historyPrepare(User $admin, string $csv): HistoricalImportBatch
{
    $file = UploadedFile::fake()->createWithContent('history.csv', $csv);
    $batch = app(UploadHistoricalImportAction::class)->execute($file, $admin, [
        'kind' => 'sales', 'source_system' => 'synthetic-test',
        'timezone' => 'Asia/Manila', 'include_inventory' => false,
    ]);

    return app(PrepareHistoricalImportAction::class)->execute($batch, [], null, (int) $batch->version);
}

function historySalesCsv(): string
{
    return "source_id,line_id,sold_at,sku,quantity,unit_price,line_total,subtotal,discount,tax,labor,total,paid,change,payment_method\n"
        ."S-1,L-1,2026-01-01 08:00:00,HIST-1,1,20.00,20.00,20.00,0.00,0.00,0.00,20.00,20.00,0.00,cash\n";
}

function historyTenantId(): string
{
    return 'history_'.Str::lower(Str::random(10));
}

function historyDomain(): string
{
    return 'history-'.Str::lower(Str::random(10)).'.test';
}

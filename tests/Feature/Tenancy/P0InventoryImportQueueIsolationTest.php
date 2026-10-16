<?php

use App\Actions\Imports\CommitInventoryImportAction;
use App\Actions\Imports\ConfirmInventoryImportAction;
use App\Actions\Imports\DispatchInventoryImportAction;
use App\Actions\Imports\PrepareInventoryImportAction;
use App\Enums\InventoryImportBatchStatus;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Jobs\CommitInventoryImport;
use App\Models\InventoryImportBatch;
use App\Models\Product;
use App\Models\StockLog;
use App\Models\User;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Bus\UniqueLock;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

test('a queued import only executes and marks failure in its recorded tenant', function (): void {
    [$firstTenant, $admin] = provisionTestTenant(
        p0ImportQueueTenantId('first'),
        p0ImportQueueDomain('first'),
    );
    [$secondTenant, $secondAdmin] = provisionTestTenant(
        p0ImportQueueTenantId('second'),
        p0ImportQueueDomain('second'),
    );

    initializeTestTenant($firstTenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);
    $batch = p0ImportQueuePrepare($admin, 'CROSS');
    app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $admin);
    $job = Queue::pushed(CommitInventoryImport::class)->sole();
    $otherTenantIdentity = new CommitInventoryImport(
        (string) $secondTenant->getTenantKey(),
        $job->batchId,
        $job->attemptToken,
        $job->dispatchToken,
        $job->attemptVersion,
        $job->duplicateStrategy,
    );

    expect($job->tenantId)->toBe((string) $firstTenant->getTenantKey())
        ->and($job->uniqueId())->not->toBe($otherTenantIdentity->uniqueId());

    $uniqueLocks = new UniqueLock(Cache::store('array'));
    try {
        // Dispatch already owns the first tenant's lock; the second may still acquire its own.
        expect($uniqueLocks->acquire($job))->toBeFalse()
            ->and($uniqueLocks->acquire($otherTenantIdentity))->toBeTrue();
    } finally {
        $uniqueLocks->release($job);
        $uniqueLocks->release($otherTenantIdentity);
    }

    $shadowAttributes = $batch->fresh()->getAttributes();
    initializeTestTenant($secondTenant);
    $shadowAttributes['actor_id'] = $secondAdmin->id;
    $shadowAttributes['confirmer_id'] = $secondAdmin->id;
    DB::connection('tenant')->table('inventory_import_batches')->insert($shadowAttributes);
    $shadowBatch = InventoryImportBatch::query()->findOrFail($job->batchId);
    expect(fn () => $job->handle(app(CommitInventoryImportAction::class)))
        ->toThrow(InventoryImportWorkflowException::class, 'tenant context');
    $job->failed(new RuntimeException('Synthetic wrong-tenant failure.'));
    expect(Product::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)
        ->and($shadowBatch->fresh()->status)->toBe(InventoryImportBatchStatus::Ready);

    initializeTestTenant($firstTenant);
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Ready);
    $job->handle(app(CommitInventoryImportAction::class));
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Completed)
        ->and(Product::query()->count())->toBe(2);
});

test('queued import fails without stock writes when its actor loses access', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        p0ImportQueueTenantId('actor'),
        p0ImportQueueDomain('actor'),
    );
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);

    $jobs = [];
    foreach (['role', 'inactive', 'deleted'] as $case) {
        $batch = p0ImportQueuePrepare($admin, Str::upper($case));
        app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $admin);
        $jobs[$case] = [$batch, Queue::pushed(CommitInventoryImport::class)->last()];
    }

    foreach ($jobs as $case => [$batch, $job]) {
        if ($case === 'role') {
            $admin->update(['role' => 'cashier']);
        } elseif ($case === 'inactive') {
            $admin->update(['is_active' => false]);
        } else {
            $admin->delete();
        }

        expect(fn () => $job->handle(app(CommitInventoryImportAction::class)))
            ->toThrow(InventoryImportWorkflowException::class);
        expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Failed)
            ->and($batch->fresh()->safe_failure_code)->toBe($case === 'deleted' ? 'approval_missing' : 'import_failed')
            ->and($batch->fresh()->dispatch_state)->toBe('failed')
            ->and(Product::query()->count())->toBe(0)
            ->and(StockLog::query()->count())->toBe(0);

        if ($case === 'role') {
            $admin->update(['role' => 'shop_admin']);
        } elseif ($case === 'inactive') {
            $admin->update(['is_active' => true]);
        }
    }
});

test('daemon loop clears a retryable A context before B fails and a central job runs', function (): void {
    [$firstTenant] = provisionTestTenant(
        p0ImportQueueTenantId('worker-a'),
        p0ImportQueueDomain('worker-a'),
    );
    [$secondTenant] = provisionTestTenant(
        p0ImportQueueTenantId('worker-b'),
        p0ImportQueueDomain('worker-b'),
    );
    tenancy()->end();

    $firstJob = p0ImportQueueEventJob((string) $firstTenant->getTenantKey());
    event(new Looping('redis', 'tenant'));
    event(new JobProcessing('redis', $firstJob));
    expect((string) tenant()->getTenantKey())->toBe((string) $firstTenant->getTenantKey());

    $retryException = new RuntimeException('Synthetic retryable failure.');
    event(new JobExceptionOccurred('redis', $firstJob, $retryException));
    event(new JobReleasedAfterException('redis', $firstJob, 5));
    event(new JobAttempted('redis', $firstJob, $retryException));
    event(new Looping('redis', 'tenant'));
    expect(tenancy()->initialized)->toBeFalse();

    $secondJob = p0ImportQueueEventJob((string) $secondTenant->getTenantKey());
    event(new JobProcessing('redis', $secondJob));
    expect((string) tenant()->getTenantKey())->toBe((string) $secondTenant->getTenantKey());
    event(new JobFailed('redis', $secondJob, new RuntimeException('Synthetic worker failure.')));
    expect(tenancy()->initialized)->toBeFalse();

    $centralJob = p0ImportQueueEventJob(null);
    event(new Looping('redis', 'tenant'));
    event(new JobProcessing('redis', $centralJob));
    expect(tenancy()->initialized)->toBeFalse();
    event(new JobProcessed('redis', $centralJob));
    expect(tenancy()->initialized)->toBeFalse();

    initializeTestTenant($firstTenant);
    $inlineJob = p0ImportQueueEventJob((string) $firstTenant->getTenantKey());
    event(new JobProcessing('sync', $inlineJob));
    event(new JobProcessed('sync', $inlineJob));
    expect((string) tenant()->getTenantKey())->toBe((string) $firstTenant->getTenantKey());
});

test('an older import payload fails closed and its expired lease can dispatch a bound replacement', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        p0ImportQueueTenantId('legacy'),
        p0ImportQueueDomain('legacy'),
    );
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);
    $batch = p0ImportQueuePrepare($admin, 'LEGACY');
    app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $admin);
    $currentJob = Queue::pushed(CommitInventoryImport::class)->sole();
    $legacyProperties = $currentJob->__serialize();
    unset($legacyProperties['tenantId']);
    $legacyJob = (new ReflectionClass(CommitInventoryImport::class))->newInstanceWithoutConstructor();
    $legacyJob->__unserialize($legacyProperties);

    expect($legacyJob->uniqueId())->toBe($currentJob->batchId.':'.$currentJob->dispatchToken);
    expect(fn () => $legacyJob->handle(app(CommitInventoryImportAction::class)))
        ->toThrow(InventoryImportWorkflowException::class, 'tenant context');
    $legacyJob->failed(new RuntimeException('Synthetic legacy payload failure.'));
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Ready)
        ->and(Product::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0);

    $batch->fresh()->forceFill(['dispatch_lease_expires_at' => now()->subSecond()])->save();
    expect(app(DispatchInventoryImportAction::class)->execute((string) $batch->id))->toBeTrue();
    $replacement = Queue::pushed(CommitInventoryImport::class)->last();
    expect($replacement->tenantId)->toBe((string) $tenant->getTenantKey())
        ->and($replacement->dispatchToken)->not->toBe($currentJob->dispatchToken);
    $replacement->handle(app(CommitInventoryImportAction::class));
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Completed)
        ->and(Product::query()->count())->toBe(2)
        ->and(StockLog::query()->count())->toBe(2);
});

function p0ImportQueuePrepare(User $admin, string $prefix): InventoryImportBatch
{
    $filename = 'inventory.csv';
    $incoming = 'incoming/'.Str::uuid().'/'.$filename;
    Storage::disk('local')->put($incoming,
        "sku,name,price,category,cost,opening_stock\n"
        ."{$prefix}-1,First,10.00,Queue,5.00,1\n"
        ."{$prefix}-2,Second,11.00,Queue,6.00,2\n",
    );

    return app(PrepareInventoryImportAction::class)->execute(
        new InventoryImportSource(
            Storage::disk('local')->path($incoming),
            $filename,
            Storage::disk('local')->path(''),
        ),
        $filename,
        $admin,
    );
}

function p0ImportQueueEventJob(?string $tenantId): SyncJob
{
    return new SyncJob(
        app(),
        json_encode($tenantId === null ? [] : ['tenant_id' => $tenantId], JSON_THROW_ON_ERROR),
        'redis',
        'tenant',
    );
}

function p0ImportQueueTenantId(string $purpose): string
{
    return 'p0_import_queue_'.$purpose.'_'.Str::lower(Str::random(8));
}

function p0ImportQueueDomain(string $purpose): string
{
    return 'p0-import-queue-'.$purpose.'-'.Str::lower(Str::random(8)).'.test';
}

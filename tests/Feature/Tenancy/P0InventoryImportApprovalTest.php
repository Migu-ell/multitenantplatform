<?php

use App\Actions\Imports\CommitInventoryImportAction;
use App\Actions\Imports\ConfirmInventoryImportAction;
use App\Actions\Imports\PrepareInventoryImportAction;
use App\Enums\InventoryImportBatchStatus;
use App\Enums\InventoryImportDuplicateStrategy;
use App\Exceptions\Imports\InventoryImportWorkflowException;
use App\Jobs\CommitInventoryImport;
use App\Models\InventoryImportBatch;
use App\Models\Product;
use App\Models\StockLog;
use App\Models\User;
use App\Services\Imports\InventoryImportPresenter;
use App\Support\Imports\InventoryImportQueueConfiguration;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

test('a separate confirmer authorizes and owns stock writes after the uploader loses access', function (): void {
    [$tenant, $uploader] = provisionTestTenant(importApprovalTenantId(), importApprovalDomain());
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);
    $confirmer = User::factory()->create(['role' => 'shop_admin', 'is_active' => true]);
    $batch = importApprovalPrepare($uploader);
    app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $confirmer);
    $uploader->update(['role' => 'cashier', 'is_active' => false]);

    Queue::pushed(CommitInventoryImport::class)->sole()->handle(app(CommitInventoryImportAction::class));

    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Completed)
        ->and((int) $batch->fresh()->actor_id)->toBe((int) $uploader->id)
        ->and((int) $batch->fresh()->confirmer_id)->toBe((int) $confirmer->id)
        ->and(Product::query()->count())->toBe(2)
        ->and(StockLog::query()->pluck('action_by')->unique()->map(fn ($id) => (int) $id)->all())
        ->toBe([(int) $confirmer->id]);
});

test('the actual confirmer is revalidated independently at worker execution', function (string $revocation): void {
    [$tenant, $uploader] = provisionTestTenant(importApprovalTenantId(), importApprovalDomain());
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);
    $confirmer = User::factory()->create(['role' => 'shop_admin', 'is_active' => true]);
    $batch = importApprovalPrepare($uploader);
    app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $confirmer);
    $job = Queue::pushed(CommitInventoryImport::class)->sole();
    match ($revocation) {
        'role' => $confirmer->update(['role' => 'cashier']),
        'inactive' => $confirmer->update(['is_active' => false]),
        'deleted' => $confirmer->delete(),
    };

    expect(fn () => $job->handle(app(CommitInventoryImportAction::class)))
        ->toThrow(InventoryImportWorkflowException::class);
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Failed)
        ->and(Product::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)
        ->and($uploader->fresh()->is_active)->toBeTrue()
        ->and($uploader->fresh()->role)->toBe('shop_admin');
})->with(['role', 'inactive', 'deleted']);

test('confirmation replay retains the first confirmer and rejects another admin with the same token', function (): void {
    [$tenant, $uploader] = provisionTestTenant(importApprovalTenantId(), importApprovalDomain());
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);
    $confirmer = User::factory()->create(['role' => 'shop_admin', 'is_active' => true]);
    $batch = importApprovalPrepare($uploader);
    $token = (string) Str::uuid();
    $version = (int) $batch->version;
    $confirm = app(ConfirmInventoryImportAction::class);
    $confirm->execute((string) $batch->id, $confirmer, InventoryImportDuplicateStrategy::Fail, $version, $token);
    $claim = $batch->fresh();
    $confirm->execute((string) $batch->id, $confirmer, InventoryImportDuplicateStrategy::Fail, $version, $token);
    expect(fn () => $confirm->execute((string) $batch->id, $uploader, InventoryImportDuplicateStrategy::Fail, $version, $token))
        ->toThrow(InventoryImportWorkflowException::class, 'out of date');
    Queue::assertPushed(CommitInventoryImport::class, 1);
    expect((int) $batch->fresh()->confirmer_id)->toBe((int) $confirmer->id)
        ->and($batch->fresh()->version)->toBe($claim->version)
        ->and($batch->fresh()->dispatch_token)->toBe($claim->dispatch_token);
});

test('confirmation reloads its caller before persisting approval', function (): void {
    [$tenant, $admin] = provisionTestTenant(importApprovalTenantId(), importApprovalDomain());
    initializeTestTenant($tenant);
    Queue::fake();
    $batch = importApprovalPrepare($admin);
    User::query()->whereKey($admin->id)->update(['is_active' => false]);
    expect(fn () => app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $admin))
        ->toThrow(InventoryImportWorkflowException::class);
    expect($batch->fresh()->confirmed_at)->toBeNull()
        ->and($batch->fresh()->confirmer_id)->toBeNull()
        ->and(Product::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('legacy confirmed imports stop with actionable feedback without inventing an approver', function (): void {
    [$tenant, $admin] = provisionTestTenant(importApprovalTenantId(), importApprovalDomain());
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);
    $batch = importApprovalPrepare($admin);
    app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $admin);
    $job = Queue::pushed(CommitInventoryImport::class)->sole();
    $batch->fresh()->forceFill(['confirmer_id' => null])->save();
    expect(fn () => app(ConfirmInventoryImportAction::class)->execute(
        (string) $batch->id, $admin, null, null, $job->attemptToken,
    ))->toThrow(InventoryImportWorkflowException::class, 'no recorded approver');
    expect(fn () => $job->handle(app(CommitInventoryImportAction::class)))
        ->toThrow(InventoryImportWorkflowException::class, 'no recorded approver');
    $job->failed(new RuntimeException('Synthetic legacy worker failure.'));
    expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Failed)
        ->and($batch->fresh()->safe_failure_code)->toBe('approval_missing')
        ->and($batch->fresh()->confirmer_id)->toBeNull()
        ->and(Storage::disk('local')->exists($batch->source_path))->toBeTrue()
        ->and(Product::query()->count())->toBe(0)
        ->and(StockLog::query()->count())->toBe(0)
        ->and(app(InventoryImportPresenter::class)->viewData($batch)['failure_message'])
        ->toContain('manager reconciliation');
    expect(importApprovalPrepare($admin)->id)->toBe($batch->id);
});

test('unconfirmed prepared imports cannot bypass approval through direct commit', function (): void {
    [$tenant, $admin] = provisionTestTenant(importApprovalTenantId(), importApprovalDomain());
    initializeTestTenant($tenant);
    $batch = importApprovalPrepare($admin);
    expect(fn () => app(CommitInventoryImportAction::class)->execute((string) $batch->id))
        ->toThrow(InventoryImportWorkflowException::class, 'approver');
    expect(Product::query()->count())->toBe(0)->and(StockLog::query()->count())->toBe(0);
});

test('unsafe import queue configurations are rejected', function (string $case): void {
    match ($case) {
        'central' => config()->set('queue.connections.redis.central', true),
        'driver' => config()->set('queue.connections.redis.driver', 'sync'),
        'unknown' => config()->set('imports.inventory.queue.connection', 'unknown-import'),
        'prefixed' => config()->set('tenancy.redis.prefixed_connections', ['default']),
        'tenant-db' => config()->set('queue.connections.redis', ['driver' => 'database', 'connection' => 'tenant', 'retry_after' => 90]),
        'timeout' => config()->set('queue.connections.redis.retry_after', CommitInventoryImport::TIMEOUT),
        'bootstrapper' => config()->set('tenancy.bootstrappers', []),
    };
    expect(fn () => InventoryImportQueueConfiguration::assertValid())->toThrow(RuntimeException::class);
})->with(['central', 'driver', 'unknown', 'prefixed', 'tenant-db', 'timeout', 'bootstrapper']);

test('a central-only import connection is rejected before confirmation or dispatch claim', function (): void {
    [$tenant, $admin] = provisionTestTenant(importApprovalTenantId(), importApprovalDomain());
    initializeTestTenant($tenant);
    Queue::fake();
    config()->set('imports.inventory.queue.threshold_rows', 1);
    config()->set('imports.inventory.queue.connection', 'central_database');
    $batch = importApprovalPrepare($admin);
    expect(fn () => app(ConfirmInventoryImportAction::class)->execute((string) $batch->id, $admin))
        ->toThrow(RuntimeException::class, 'unsafe');
    expect($batch->fresh()->confirmed_at)->toBeNull()
        ->and($batch->fresh()->confirmer_id)->toBeNull()
        ->and($batch->fresh()->dispatch_token)->toBeNull()
        ->and(Product::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

function importApprovalPrepare(User $uploader): InventoryImportBatch
{
    $incoming = 'incoming/'.Str::uuid().'/approval.csv';
    Storage::disk('local')->put($incoming,
        "sku,name,price,opening_stock\nAPPROVAL-1,First,10.00,1\nAPPROVAL-2,Second,11.00,2\n",
    );

    return app(PrepareInventoryImportAction::class)->execute(
        new InventoryImportSource(Storage::disk('local')->path($incoming), 'approval.csv', Storage::disk('local')->path('')),
        'approval.csv', $uploader,
    );
}

function importApprovalTenantId(): string
{
    return 'p0_import_approval_'.Str::lower(Str::random(10));
}

function importApprovalDomain(): string
{
    return 'p0-import-approval-'.Str::lower(Str::random(10)).'.test';
}

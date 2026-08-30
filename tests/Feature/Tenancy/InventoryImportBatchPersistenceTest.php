<?php

use App\Enums\InventoryImportBatchStatus;
use App\Enums\InventoryImportDuplicateStrategy;
use App\Models\InventoryImportBatch;
use App\Models\User;
use App\Policies\InventoryImportBatchPolicy;
use App\Services\Tenancy\TenantCopyManifest;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

test('tenant deployment creates the import batch persistence contract', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        importPersistenceTenantId('schema'),
        importPersistenceDomain('schema'),
    );
    initializeTestTenant($tenant);

    $batch = InventoryImportBatch::query()->create(importPersistenceAttributes(
        actorId: $admin->getKey(),
        fingerprint: hash('sha256', 'schema-import'),
    ));
    $dispatchIndex = collect(Schema::connection('tenant')->getIndexes('inventory_import_batches'))
        ->firstWhere('name', 'inventory_import_dispatch_token_index');

    expect(Schema::connection('tenant')->hasTable('inventory_import_batches'))->toBeTrue()
        ->and(Schema::connection('tenant')->hasColumns('inventory_import_batches', [
            'attempt_version',
            'dispatch_token',
            'dispatch_state',
            'dispatch_attempts',
            'dispatch_lease_expires_at',
            'worker_acknowledged_at',
        ]))->toBeTrue()
        ->and($dispatchIndex['unique'] ?? false)->toBeTrue()
        ->and(array_keys(app(TenantMigrationRunner::class)->expectedEvidence()['files']))
        ->toContain('2026_08_12_164336_create_inventory_import_batches_table')
        ->and(app(TenantCopyManifest::class)->targetOnlyTables())
        ->toContain('inventory_import_batches')
        ->and($batch->getConnectionName())->toBe('tenant')
        ->and(Str::isUuid((string) $batch->getKey()))->toBeTrue()
        ->and($batch->status)->toBe(InventoryImportBatchStatus::Uploaded)
        ->and($batch->duplicate_strategy)->toBe(InventoryImportDuplicateStrategy::Fail)
        ->and($batch->mapping)->toBe(['item_code' => 'sku', 'description' => 'name'])
        ->and($batch->total_rows)->toBe(0)
        ->and($batch->expires_at)->toBeInstanceOf(DateTimeImmutable::class)
        ->and($batch->actor->is($admin))->toBeTrue()
        ->and($batch->getFillable())->not->toContain(
            'status',
            'total_rows',
            'valid_rows',
            'invalid_rows',
            'created_rows',
            'updated_rows',
            'skipped_rows',
            'report_disk',
            'report_path',
            'safe_failure_code',
        )
        ->and($batch->toArray())->not->toHaveKeys([
            'source_sha256',
            'idempotency_fingerprint',
            'source_disk',
            'source_path',
            'original_filename',
            'confirmation_token',
            'dispatch_token',
            'report_disk',
            'report_path',
        ]);
});

test('import batch actor foreign key preserves the batch when its user is removed', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        importPersistenceTenantId('actor'),
        importPersistenceDomain('actor'),
    );
    initializeTestTenant($tenant);

    $batch = InventoryImportBatch::query()->create(importPersistenceAttributes(
        actorId: $admin->getKey(),
        fingerprint: hash('sha256', 'actor-import'),
    ));

    User::query()->findOrFail($admin->getKey())->delete();

    expect($batch->fresh())->not->toBeNull()
        ->and($batch->fresh()->actor_id)->toBeNull();
});

test('idempotency fingerprint is unique inside one tenant and reusable by another tenant', function (): void {
    [$firstTenant] = provisionTestTenant(
        importPersistenceTenantId('first'),
        importPersistenceDomain('first'),
    );
    [$secondTenant] = provisionTestTenant(
        importPersistenceTenantId('second'),
        importPersistenceDomain('second'),
    );
    $fingerprint = hash('sha256', 'same-source-and-options');

    initializeTestTenant($firstTenant);
    $firstBatch = InventoryImportBatch::query()->create(importPersistenceAttributes(
        fingerprint: $fingerprint,
    ));

    expect(fn () => InventoryImportBatch::query()->create(importPersistenceAttributes(
        fingerprint: $fingerprint,
    )))->toThrow(QueryException::class);

    initializeTestTenant($secondTenant);
    $secondBatch = InventoryImportBatch::query()->create(importPersistenceAttributes(
        fingerprint: $fingerprint,
    ));

    expect(InventoryImportBatch::query()->pluck('id')->all())
        ->toBe([(string) $secondBatch->getKey()]);

    initializeTestTenant($firstTenant);

    expect(InventoryImportBatch::query()->pluck('id')->all())
        ->toBe([(string) $firstBatch->getKey()]);
});

test('only shop administrators may manage inventory import batches', function (): void {
    $policy = Gate::getPolicyFor(InventoryImportBatch::class);
    $batch = new InventoryImportBatch;
    $shopAdmin = new User(['role' => 'shop_admin']);
    $cashier = new User(['role' => 'cashier']);
    $technician = new User(['role' => 'technician']);

    expect($policy)->toBeInstanceOf(InventoryImportBatchPolicy::class)
        ->and($policy->viewAny($shopAdmin))->toBeTrue()
        ->and($policy->create($shopAdmin))->toBeTrue()
        ->and($policy->view($shopAdmin, $batch))->toBeTrue()
        ->and($policy->update($shopAdmin, $batch))->toBeTrue()
        ->and($policy->delete($shopAdmin, $batch))->toBeFalse()
        ->and($policy->viewAny($cashier))->toBeFalse()
        ->and($policy->create($technician))->toBeFalse();
});

/** @return array<string, mixed> */
function importPersistenceAttributes(?int $actorId = null, ?string $fingerprint = null): array
{
    return [
        'actor_id' => $actorId,
        'adapter' => 'magjp_spreadsheet',
        'adapter_version' => '1.0',
        'source_sha256' => hash('sha256', 'sample-source'),
        'idempotency_fingerprint' => $fingerprint ?? hash('sha256', (string) Str::uuid()),
        'source_disk' => 'local',
        'source_path' => 'imports/private/source.csv',
        'original_filename' => 'inventory.csv',
        'sheet_name' => null,
        'delimiter' => ',',
        'mapping' => ['item_code' => 'sku', 'description' => 'name'],
        'duplicate_strategy' => InventoryImportDuplicateStrategy::Fail,
        'expires_at' => now()->addDay(),
    ];
}

function importPersistenceTenantId(string $purpose): string
{
    return 'import_persistence_'.$purpose.'_'.Str::lower(Str::random(8));
}

function importPersistenceDomain(string $purpose): string
{
    return 'import-persistence-'.$purpose.'-'.Str::lower(Str::random(8)).'.test';
}

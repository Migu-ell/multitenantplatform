<?php

use App\Actions\Imports\PrepareInventoryImportAction;
use App\Enums\InventoryImportBatchStatus;
use App\Enums\InventoryImportDuplicateStrategy;
use App\Models\InventoryImportBatch;
use App\Models\User;
use App\Services\Imports\PrivateInventoryImportStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

test('scheduled retention expires drafts and purges only each tenants private artifacts', function (): void {
    [$tenantA, $adminA] = provisionTestTenant(
        inventoryRetentionTenantId('a'),
        inventoryRetentionDomain('a'),
    );
    [$tenantB, $adminB] = provisionTestTenant(
        inventoryRetentionTenantId('b'),
        inventoryRetentionDomain('b'),
    );
    $sharedBatchId = (string) Str::uuid();

    inventoryRetentionDraft($tenantA, $adminA, $sharedBatchId, 'tenant-a-source');
    inventoryRetentionDraft($tenantB, $adminB, $sharedBatchId, 'tenant-b-source');

    tenancy()->end();
    $this->artisan('imports:purge')->assertSuccessful();

    foreach ([[$tenantA, 'tenant-a-source'], [$tenantB, 'tenant-b-source']] as [$tenant, $source]) {
        initializeTestTenant($tenant);
        $batch = InventoryImportBatch::query()->findOrFail($sharedBatchId);

        expect($batch->status)->toBe(InventoryImportBatchStatus::Expired)
            ->and($batch->source_path)->toBeNull()
            ->and($batch->original_filename)->toBeNull()
            ->and($batch->report_metadata['status'])->toBe('expired')
            ->and(Storage::disk('local')->exists("inventory-imports/{$sharedBatchId}/source.csv"))->toBeFalse()
            ->and($batch->source_sha256)->toBe(hash('sha256', $source));
        tenancy()->end();
    }
});

test('private import storage refuses paths outside a UUID batch directory', function (): void {
    expect(fn () => app(PrivateInventoryImportStorage::class)->deleteFile('../source.csv'))
        ->toThrow(RuntimeException::class, 'stored safely');
});

test('private import deletion binds an artifact to its current batch UUID', function (): void {
    $batchId = (string) Str::uuid();
    $otherBatchId = (string) Str::uuid();
    $path = "inventory-imports/{$otherBatchId}/source.csv";
    Storage::disk('local')->put($path, 'must-remain');

    expect(fn () => app(PrivateInventoryImportStorage::class)->deleteFileForBatch($batchId, $path))
        ->toThrow(RuntimeException::class, 'stored safely')
        ->and(Storage::disk('local')->get($path))->toBe('must-remain');

    Storage::disk('local')->deleteDirectory("inventory-imports/{$otherBatchId}");
});

test('validation lease recovery waits for the batch lock then reconciles staged data for a different remap', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        inventoryRetentionTenantId('lease'),
        inventoryRetentionDomain('lease'),
    );
    initializeTestTenant($tenant);
    $batchId = (string) Str::uuid();
    $source = "Old SKU,New SKU,Product Name,Selling Price\nOLD-1,NEW-1,Recovered item,25.00\n";
    $sourcePath = "inventory-imports/{$batchId}/source.csv";
    $stagedPath = "inventory-imports/{$batchId}/staged.json";
    Storage::disk('local')->put($sourcePath, $source);
    Storage::disk('local')->put($stagedPath, 'orphaned-staged-content');
    $batch = new InventoryImportBatch;
    $batch->forceFill([
        'id' => $batchId,
        'actor_id' => $admin->getKey(),
        'adapter' => 'csv',
        'adapter_version' => '1',
        'source_sha256' => hash('sha256', $source),
        'idempotency_fingerprint' => hash('sha256', $source),
        'source_disk' => PrivateInventoryImportStorage::DISK,
        'source_path' => $sourcePath,
        'original_filename' => 'inventory.csv',
        'mapping' => [
            'sku' => 'Old SKU',
            'name' => 'Product Name',
            'price' => 'Selling Price',
        ],
        'mapping_fingerprint' => hash('sha256', 'old-mapping'),
        'staged_sha256' => hash('sha256', 'orphaned-staged-content'),
        'staged_disk' => PrivateInventoryImportStorage::DISK,
        'staged_path' => $stagedPath,
        'expires_at' => now()->addHour(),
        'status' => InventoryImportBatchStatus::Validating,
        'validation_lease_expires_at' => now()->subSecond(),
    ])->save();
    $version = (int) $batch->version;

    $holderConnection = 'inventory_lease_holder';
    $previousConfiguration = config("database.connections.{$holderConnection}");
    config()->set("database.connections.{$holderConnection}", config('database.connections.tenant'));
    DB::purge($holderConnection);
    $lockName = 'iib:'.substr(hash('sha256', (string) $tenant->getTenantKey().'|'.$batchId), 0, 59);
    $acquired = DB::connection($holderConnection)->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName]);
    expect((int) ($acquired->acquired ?? 0))->toBe(1);
    tenancy()->end();

    try {
        $this->artisan('imports:dispatch-pending')->assertSuccessful();

        initializeTestTenant($tenant);
        expect($batch->fresh()->status)->toBe(InventoryImportBatchStatus::Validating)
            ->and(Storage::disk('local')->exists($stagedPath))->toBeTrue();
        tenancy()->end();

        DB::connection($holderConnection)->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        $this->artisan('imports:dispatch-pending')->assertSuccessful();

        initializeTestTenant($tenant);
        $recovered = $batch->fresh();
        expect($recovered->status)->toBe(InventoryImportBatchStatus::Uploaded)
            ->and($recovered->validation_lease_expires_at)->toBeNull()
            ->and($recovered->safe_failure_code)->toBe('validation_interrupted')
            ->and($recovered->version)->toBe($version + 1)
            ->and($recovered->mapping['sku'])->toBe('Old SKU')
            ->and(Storage::disk('local')->exists($stagedPath))->toBeFalse();

        $prepared = app(PrepareInventoryImportAction::class)->prepareExisting(
            $recovered,
            InventoryImportDuplicateStrategy::Fail,
            [
                'sku' => 'New SKU',
                'name' => 'Product Name',
                'price' => 'Selling Price',
            ],
            null,
            (int) $recovered->version,
        );
        expect($prepared->status)->toBe(InventoryImportBatchStatus::Ready)
            ->and($prepared->mapping['sku'])->toBe(1);
    } finally {
        try {
            DB::connection($holderConnection)->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        } catch (Throwable) {
        }
        DB::purge($holderConnection);
        config()->set("database.connections.{$holderConnection}", $previousConfiguration);
    }
});

function inventoryRetentionDraft($tenant, User $admin, string $batchId, string $contents): void
{
    initializeTestTenant($tenant);
    $path = "inventory-imports/{$batchId}/source.csv";
    Storage::disk('local')->put($path, $contents);

    $batch = new InventoryImportBatch;
    $batch->forceFill([
        'id' => $batchId,
        'actor_id' => $admin->getKey(),
        'adapter' => 'csv',
        'adapter_version' => '1',
        'source_sha256' => hash('sha256', $contents),
        'idempotency_fingerprint' => hash('sha256', $contents),
        'source_disk' => PrivateInventoryImportStorage::DISK,
        'source_path' => $path,
        'original_filename' => 'inventory.csv',
        'expires_at' => now()->subMinute(),
    ])->save();
    tenancy()->end();
}

function inventoryRetentionTenantId(string $suffix): string
{
    return 'inventory_retention_'.$suffix.'_'.Str::lower(Str::random(8));
}

function inventoryRetentionDomain(string $suffix): string
{
    return 'inventory-retention-'.$suffix.'-'.Str::lower(Str::random(8)).'.test';
}

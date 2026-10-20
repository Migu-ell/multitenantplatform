<?php

declare(strict_types=1);

use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Tenant;
use App\Services\Tenancy\TenantSchemaDeploymentRecorder;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\MySqlTenantProvisioningLock;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
$mode = $argv[1] ?? 'inspect';
if (! in_array($mode, ['inspect', 'apply'], true)) {
    throw new LogicException('Choose inspect or apply for this local-only additive update.');
}
$allowed = ['browser-e2e', 'browser-isolation-b', 'browser-history-import-20261006', 'browser-pos-import-20261007'];
$tenants = Tenant::query()->orderBy('id')->get();
if ($tenants->pluck('id')->sort()->values()->all() !== collect($allowed)->sort()->values()->all()) {
    throw new LogicException('The four known local review shops must match before this update.');
}
$newColumns = ['products' => ['warranty_days'], 'sales' => ['purchaser_name'], 'sale_items' => ['warranty_days'], 'quotations' => ['discount_type']];
$snapshot = function (string $database, bool $backup = false) use ($newColumns): array {
    MySqlTenantIdentifier::assertDatabaseName($database);
    $connection = DB::connection('tenant_provisioner');
    $tables = $connection->table('information_schema.tables')->where('TABLE_SCHEMA', $database)->where('TABLE_TYPE', 'BASE TABLE')->orderBy('TABLE_NAME')->pluck('TABLE_NAME');
    $result = [];
    foreach ($tables as $table) {
        if ($table === 'rma_claims') {
            if ($connection->table($database.'.'.$table)->exists()) {
                throw new LogicException('RMA claims already exist; this initial rollout helper cannot be reused.');
            }
            continue;
        }
        if ($table === 'migrations' && ! $backup) {
            continue;
        }
        $rows = $connection->table($database.'.'.$table)->get()->map(function ($row) use ($table, $newColumns): array {
            $values = (array) $row;
            foreach ($newColumns[$table] ?? [] as $column) {
                unset($values[$column]);
            }
            ksort($values);

            return $values;
        })->all();
        usort($rows, fn ($first, $second) => strcmp(json_encode($first, JSON_THROW_ON_ERROR), json_encode($second, JSON_THROW_ON_ERROR)));
        $result[$table] = $backup ? $rows : ['count' => count($rows), 'sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
    }

    return $result;
};
$directory = storage_path('app/private/shop-refinements/'.gmdate('Ymd-His'));
if ($mode === 'apply' && ! mkdir($directory, 0700, true)) {
    throw new RuntimeException('Private backup directory could not be created.');
}
$summaries = [];
foreach ($tenants as $tenant) {
    $database = MySqlTenantIdentifier::databaseNameFor($tenant);
    $pending = array_values(array_diff(array_keys(app(TenantMigrationRunner::class)->expectedEvidence()['files']), DB::connection('tenant_provisioner')->table($database.'.migrations')->pluck('migration')->all()));
    if ($mode === 'inspect') {
        $summaries[] = ['tenant' => $tenant->id, 'pending' => $pending];
        continue;
    }
    if (count($pending) !== 3 || collect($pending)->contains(fn ($migration) => ! str_starts_with($migration, '2026_10_09_110'))) {
        throw new LogicException('Only the three new shop-refinement migrations may be applied.');
    }
    app(MySqlTenantProvisioningLock::class)->run($tenant, function () use ($tenant, $database, $snapshot, $directory): void {
        $before = $snapshot($database);
        $path = $directory.'/'.$tenant->id.'-before.json';
        file_put_contents($path, json_encode($snapshot($database, true), JSON_THROW_ON_ERROR));
        chmod($path, 0600);
        app(TenantMigrationRunner::class)->migrate($tenant);
        if ($before !== $snapshot($database)) {
            throw new LogicException('Original local business/account fields changed; preserve the backup for review.');
        }
        app(TenantSchemaDeploymentRecorder::class)->record($tenant, $tenant->currentProvisioningAttempt);
        if (! app(AssessTenantRuntimeReadiness::class)->assess($tenant->fresh())) {
            throw new LogicException('Local tenant readiness did not recover after schema attestation.');
        }
        file_put_contents($directory.'/'.$tenant->id.'-verified-hashes.json', json_encode($before, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        chmod($directory.'/'.$tenant->id.'-verified-hashes.json', 0600);
    });
    $summaries[] = ['tenant' => $tenant->id, 'original_fields_preserved' => true, 'runtime_ready' => true];
}
echo json_encode(['local_only' => true, 'mode' => $mode, 'tenants' => $summaries], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;

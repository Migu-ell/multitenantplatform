<?php

declare(strict_types=1);

use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
$phase = $argv[1] ?? '';
if (! in_array($phase, ['before', 'after'], true)) {
    throw new LogicException('Expected before or after.');
}
$snapshots = [];
$tables = ['products', 'categories', 'sales', 'sale_items', 'stock_logs', 'inventory_import_batches',
    'users', 'customers', 'repair_jobs', 'quotations', 'quotation_items',
    'historical_import_batches', 'historical_import_records', 'rma_claims'];
$connection = DB::connection('tenant_provisioner');
foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
    $database = MySqlTenantIdentifier::databaseNameFor($tenant);
    $existing = $connection->table('information_schema.tables')->where('table_schema', $database)
        ->whereIn('table_name', $tables)->pluck('TABLE_NAME')->all();
    foreach ($existing as $table) {
        $digest = hash_init('sha256');
        $count = 0;
        foreach ($connection->table($database.'.'.$table)->orderBy('id')->cursor() as $row) {
            $values = (array) $row;
            ksort($values);
            hash_update($digest, json_encode($values, JSON_THROW_ON_ERROR)."\n");
            $count++;
        }
        $snapshots[(string) $tenant->id][$table] = ['count' => $count, 'sha256' => hash_final($digest)];
    }
}
$directory = storage_path('framework/testing/forecast-preservation-20261016');
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
$path = $directory.'/'.$phase.'.json';
if ($phase === 'before' && file_exists($path)) {
    throw new LogicException('Preserve the existing baseline; do not overwrite it.');
}
file_put_contents($path, json_encode($snapshots, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
chmod($path, 0600);
if ($phase === 'after' && json_decode(file_get_contents($directory.'/before.json'), true, flags: JSON_THROW_ON_ERROR) !== $snapshots) {
    throw new LogicException('Existing tenant business/account hashes changed; inspect private snapshots.');
}
echo json_encode(['phase' => $phase, 'tenant_count' => count($snapshots),
    'table_count' => array_sum(array_map('count', $snapshots)), 'unchanged' => $phase === 'after'], JSON_THROW_ON_ERROR).PHP_EOL;

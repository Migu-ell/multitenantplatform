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
    throw new LogicException('Choose before or after for the local preservation check.');
}
$snapshots = [];
foreach (['browser-e2e', 'browser-isolation-b', 'browser-history-import-20261006'] as $id) {
    $tenant = Tenant::query()->findOrFail($id);
    $database = MySqlTenantIdentifier::databaseNameFor($tenant);
    foreach (['products', 'categories', 'sales', 'sale_items', 'stock_logs', 'inventory_import_batches',
        'users', 'customers', 'repair_jobs', 'quotations', 'quotation_items',
        'historical_import_batches', 'historical_import_records'] as $table) {
        $rows = DB::connection('tenant_provisioner')->table($database.'.'.$table)->orderBy('id')->get()->all();
        $snapshots[$id][$table] = ['count' => count($rows), 'sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
    }
}
$directory = storage_path('framework/testing/pos-import-export');
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
$path = $directory.'/preservation-'.$phase.'.json';
file_put_contents($path, json_encode($snapshots, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
chmod($path, 0600);
if ($phase === 'after') {
    $before = json_decode(file_get_contents($directory.'/preservation-before.json'), true, 512, JSON_THROW_ON_ERROR);
    if ($before !== $snapshots) {
        throw new LogicException('Local existing business rows or account hashes changed. Preserve snapshots for review.');
    }
}
echo json_encode(['local_existing_tenants' => array_keys($snapshots), 'phase' => $phase,
    'existing_tables_verified' => 13, 'business_and_account_hashes_equal' => $phase === 'after'], JSON_THROW_ON_ERROR).PHP_EOL;

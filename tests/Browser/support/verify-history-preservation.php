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

$snapshots = [];
foreach (['browser-e2e', 'browser-isolation-b'] as $id) {
    $tenant = Tenant::query()->findOrFail($id);
    $database = MySqlTenantIdentifier::databaseNameFor($tenant);
    foreach (['products', 'sales', 'sale_items', 'stock_logs', 'inventory_import_batches', 'users', 'customers', 'repair_jobs'] as $table) {
        $rows = DB::connection('tenant_provisioner')->table($database.'.'.$table)->orderBy('id')->get()->map(function ($row): array {
            $values = (array) $row;
            unset($values['terms_accepted_version'], $values['terms_accepted_at']);

            return $values;
        })->all();
        $snapshots[$id][$table] = [
            'count' => count($rows),
            'sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)),
        ];
    }
}

echo json_encode($snapshots, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;

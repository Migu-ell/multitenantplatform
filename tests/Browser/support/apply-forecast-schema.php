<?php

declare(strict_types=1);

use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
if (app()->isDownForMaintenance()) {
    throw new LogicException('Existing maintenance state must be preserved.');
}
$expected = array_keys(app(TenantMigrationRunner::class)->expectedEvidence()['files']);
$tenants = Tenant::query()->orderBy('id')->get();
$migration = '2026_10_16_000001_create_forecast_revisions_table';
foreach ($tenants as $tenant) {
    $database = MySqlTenantIdentifier::databaseNameFor($tenant);
    $applied = DB::connection('tenant_provisioner')->table($database.'.migrations')->pluck('migration')->all();
    if (array_diff($applied, $expected) !== [] || array_values(array_diff($expected, $applied)) !== [$migration]) {
        throw new LogicException('Only the new forecast revision table may be pending.');
    }
}
Artisan::call('down');
try {
    $exit = Artisan::call('tenancy:deploy-schema', ['--tenant' => $tenants->pluck('id')->all()]);
    if ($exit !== 0) {
        throw new RuntimeException('Local forecast schema verification failed.');
    }
    echo json_encode(['local_schema_verified' => true, 'tenants' => $tenants->count(),
        'added_table' => 'forecast_revisions', 'business_rows_written' => 0], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    Artisan::call('up');
}

<?php

declare(strict_types=1);

use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
$excluded = ['products' => ['warranty_days'], 'sales' => ['purchaser_name'], 'sale_items' => ['warranty_days'], 'quotations' => ['discount_type']];
$summaries = [];
foreach (['browser-e2e', 'browser-isolation-b', 'browser-history-import-20261006', 'browser-pos-import-20261007'] as $id) {
    $paths = glob(storage_path('app/private/shop-refinements/*/'.$id.'-verified-hashes.json')) ?: [];
    sort($paths);
    if ($paths === []) {
        throw new LogicException('Verified local preservation hashes are missing.');
    }
    $before = json_decode(file_get_contents(end($paths)), true, flags: JSON_THROW_ON_ERROR);
    $originalRows = json_decode(file_get_contents(str_replace('-verified-hashes.json', '-before.json', end($paths))), true, flags: JSON_THROW_ON_ERROR);
    $tenant = Tenant::findOrFail($id);
    $database = MySqlTenantIdentifier::databaseNameFor($tenant);
    $changes = [];
    foreach ($before as $table => $fingerprint) {
        $rows = DB::connection('tenant_provisioner')->table($database.'.'.$table)->get()->map(function ($row) use ($excluded, $table): array {
            $values = (array) $row;
            foreach ($excluded[$table] ?? [] as $field) {
                unset($values[$field]);
            }
            ksort($values);

            return $values;
        })->all();
        usort($rows, fn ($first, $second) => strcmp(json_encode($first, JSON_THROW_ON_ERROR), json_encode($second, JSON_THROW_ON_ERROR)));
        if ($fingerprint !== ['count' => count($rows), 'sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))]) {
            $fields = [];
            $changedExisting = 0;
            $currentById = collect($rows)->keyBy('id');
            foreach ($originalRows[$table] as $original) {
                if (! isset($original['id'])) {
                    continue;
                }
                $current = $currentById->get($original['id']);
                if ($current === null) {
                    $changedExisting++;
                    continue;
                }
                $different = array_keys(array_diff_assoc($original, $current));
                if ($different !== []) {
                    $changedExisting++;
                    $fields = array_unique(array_merge($fields, $different));
                }
            }
            $changes[] = ['table' => $table, 'before_count' => $fingerprint['count'], 'current_count' => count($rows), 'existing_rows_changed' => $changedExisting, 'changed_fields' => array_values($fields)];
        }
    }
    $ready = app(AssessTenantRuntimeReadiness::class)->assess($tenant);
    if (! $ready) {
        throw new LogicException('Local tenant runtime readiness is not current.');
    }
    $summaries[] = ['tenant' => $id, 'unchanged_tables' => count($before) - count($changes), 'live_changes_retained' => $changes, 'runtime_ready' => true];
}
$synthetic = Tenant::findOrFail('browser-shop-refinements-20261009');
if (! app(AssessTenantRuntimeReadiness::class)->assess($synthetic)) {
    throw new LogicException('The synthetic workflow review shop is not ready.');
}
echo json_encode(['original_shops' => $summaries, 'synthetic_review_runtime_ready' => true], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;

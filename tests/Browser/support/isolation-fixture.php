<?php

declare(strict_types=1);

use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Actions\Tenancy\ProvisionTenant;
use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();

app(BrowserFixtureManager::class)->assertSafe();
$mode = $argv[1] ?? 'snapshot';
if (! in_array($mode, ['snapshot', 'create'], true)) {
    throw new LogicException('Expected snapshot or create. This harness never resets fixtures.');
}
$original = Tenant::query()->findOrFail('browser-e2e');
if (! app(AssessTenantRuntimeReadiness::class)->assess($original)) {
    throw new LogicException('Existing rehearsal tenant must pass current schema readiness first.');
}
$before = isolationSnapshot($original);

if ($mode === 'create') {
    $id = 'browser-isolation-b';
    $domain = $id.'.localhost';
    $database = MySqlTenantIdentifier::databaseNameFor(new Tenant(['id' => $id]));
    $connection = DB::connection('tenant_provisioner');
    $lock = 'magjp:browser-isolation:additive:v1';
    if ((int) $connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])->acquired !== 1) {
        throw new LogicException('Another additive isolation setup is already running.');
    }

    try {
        if (Tenant::query()->whereKey($id)->exists()
            || DB::connection('central')->table('domains')->where('domain', $domain)->exists()
            || $connection->selectOne('SELECT 1 AS present FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?', [$database]) !== null
            || $connection->table('mysql.user')->where('User', MySqlTenantIdentifier::runtimeUsernameForTenantId($id))->exists()
        ) {
            throw new LogicException('Reserved isolation tenant/domain/database/account is already occupied; no changes made.');
        }
        $password = config('browser-testing.credentials.password');
        if (! is_string($password) || strlen($password) < 12) {
            throw new LogicException('Fixture password is missing or invalid.');
        }
        tenancy()->initialize($original->fresh());
        try {
            $matchingProducts = Product::query()->where('is_active', true)->where('stock', '>', 0)
                ->orderBy('id')->limit(2)->get(['id', 'sku'])->toArray();
        } finally {
            tenancy()->end();
        }
        if (count($matchingProducts) !== 2) {
            throw new LogicException('Need two existing active products to rehearse colliding local ids.');
        }
        [$tenant, $attempt] = DB::connection('central')->transaction(function () use ($id, $password): array {
            $tenant = Tenant::query()->create([
                'id' => $id, 'shop_name' => 'Synthetic Printing Isolation Shop B',
                'owner_name' => 'Synthetic Isolation Manager B', 'email' => 'owner@browser-isolation-b.test',
                'status' => 'pending', 'requested_status' => 'active',
            ]);
            $attempt = TenantProvisioningAttempt::startForTenant($tenant, 1, 'active', Hash::make($password));
            $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();

            return [$tenant, $attempt];
        });
        app(ProvisionTenant::class)->provision((string) $attempt->getKey(), (int) $attempt->run_generation);
        $tenant = $tenant->fresh();
        if (! app(AssessTenantRuntimeReadiness::class)->assess($tenant)) {
            throw new LogicException('New isolation tenant failed readiness; preserve it for diagnosis.');
        }
        tenancy()->initialize($tenant);
        try {
            DB::connection('tenant')->transaction(function () use ($matchingProducts): void {
                foreach ($matchingProducts as $index => $originalProduct) {
                    Product::query()->create([
                        'id' => $originalProduct['id'], 'sku' => $originalProduct['sku'],
                        'name' => 'Synthetic B '.($index === 0 ? 'tarpaulin stock item' : 'printing paper item'),
                        'price' => $index === 0 ? '25.00' : '10.00', 'cost' => '5.00',
                        'stock' => 50, 'low_stock_threshold' => 5, 'uom' => 'piece',
                        'alt_factor' => 1, 'is_active' => true,
                    ]);
                }
            });
        } finally {
            tenancy()->end();
        }
        $manifest = [
            'version' => 1, 'synthetic' => true, 'central_database' => 'magjp_browser',
            'tenant_id' => $id, 'domain' => $domain, 'database' => $database,
            'attempt_id' => (string) $attempt->getKey(), 'admin_email' => $tenant->email,
            'matching_product_ids' => array_column($matchingProducts, 'id'),
            'created_at' => now()->toIso8601String(),
        ];
        $path = storage_path('framework/testing/browser-isolation-fixture.json');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
        if ($before !== isolationSnapshot($original->fresh())) {
            throw new RuntimeException('Existing rehearsal changed during additive setup; inspect before continuing.');
        }
    } finally {
        $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
    }
}

$snapshots = ['browser-e2e' => isolationSnapshot($original->fresh())];
if (($second = Tenant::query()->find('browser-isolation-b')) !== null) {
    $snapshots['browser-isolation-b'] = isolationSnapshot($second);
}
echo json_encode(['mode' => $mode, 'snapshots' => $snapshots], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;

function isolationSnapshot(Tenant $tenant): array
{
    tenancy()->initialize($tenant);
    try {
        $result = [];
        foreach (['products', 'sales', 'sale_items', 'stock_logs', 'inventory_import_batches'] as $table) {
            $rows = DB::connection('tenant')->table($table)->orderBy('id')->get()->toArray();
            $result[$table] = ['count' => count($rows), 'sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
        }

        return $result;
    } finally {
        tenancy()->end();
    }
}

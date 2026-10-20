<?php

declare(strict_types=1);

use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Actions\Tenancy\ProvisionTenant;
use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();

$id = 'browser-history-import-20261006';
$domain = $id.'.localhost';
if (Tenant::query()->whereKey($id)->exists()) {
    throw new LogicException('The reserved historical-import fixture already exists; no reset is allowed.');
}
$password = bin2hex(random_bytes(18));
$hash = Hash::make($password);
$tenant = DB::connection('central')->transaction(function () use ($id, $domain, $hash): Tenant {
    $tenant = Tenant::query()->create([
        'id' => $id,
        'shop_name' => 'Synthetic historical import review',
        'owner_name' => 'Synthetic import manager',
        'email' => 'manager@'.$domain,
        'status' => 'pending',
        'requested_status' => 'active',
    ]);
    $attempt = TenantProvisioningAttempt::startForTenant($tenant, 1, 'active', $hash);
    $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();

    return $tenant;
});
app(ProvisionTenant::class)->provision((string) $tenant->current_provisioning_attempt_id, 1);
$tenant = $tenant->fresh();
if (! app(AssessTenantRuntimeReadiness::class)->assess($tenant)) {
    throw new LogicException('Historical import fixture readiness failed; preserve it for diagnosis.');
}
tenancy()->initialize($tenant);
try {
    Product::query()->create([
        'sku' => 'HISTORY-USB', 'name' => 'Synthetic history cable',
        'price' => '10.00', 'cost' => '1.00', 'stock' => 200,
        'tracks_stock' => true, 'uom' => 'piece', 'low_stock_threshold' => 10,
        'is_active' => true,
    ]);
    User::query()->create([
        'name' => 'Synthetic history technician',
        'email' => 'technician@history.example.test',
        'password' => $hash, 'role' => 'technician', 'is_active' => true,
    ]);
} finally {
    tenancy()->end();
}
File::ensureDirectoryExists(storage_path('framework/testing/history-import'));
$privatePath = storage_path('framework/testing/history-import/browser-fixture-private.json');
File::put($privatePath, json_encode([
    'synthetic' => true, 'tenant_id' => $id, 'domain' => $domain,
    'email' => 'manager@'.$domain, 'password' => $password,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
chmod($privatePath, 0600);
unset($password);
echo "Created a separate synthetic historical-import review tenant; rehearsal shops were unchanged.\n";

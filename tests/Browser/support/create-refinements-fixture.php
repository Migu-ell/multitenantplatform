<?php

declare(strict_types=1);

use App\Actions\Sales\RecordSaleAction;
use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Actions\Tenancy\ProvisionTenant;
use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
$id = 'browser-shop-refinements-20261009';
$domain = $id.'.localhost';
if (Tenant::whereKey($id)->exists()) {
    throw new LogicException('This synthetic review shop already exists. Never reset it.');
}
$password = bin2hex(random_bytes(18));
$hash = Hash::make($password);
$tenant = DB::connection('central')->transaction(function () use ($id, $domain, $hash): Tenant {
    $tenant = Tenant::create(['id' => $id, 'shop_name' => 'Synthetic workflow review', 'owner_name' => 'Synthetic manager', 'email' => 'manager@'.$domain, 'status' => 'pending', 'requested_status' => 'active']);
    $attempt = TenantProvisioningAttempt::startForTenant($tenant, 1, 'active', $hash);
    $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->id])->save();

    return $tenant;
});
app(ProvisionTenant::class)->provision($tenant->current_provisioning_attempt_id, 1);
$tenant = $tenant->fresh();
if (! app(AssessTenantRuntimeReadiness::class)->assess($tenant)) {
    throw new LogicException('Synthetic shop provisioning failed. Preserve it for diagnosis.');
}
$directory = storage_path('framework/testing/shop-refinements');
tenancy()->initialize($tenant);
try {
    $admin = User::where('role', 'shop_admin')->firstOrFail();
    $product = Product::create(['sku' => 'WARRANTY-001', 'name' => 'Warranty device', 'price' => '100.00', 'cost' => '60.00', 'stock' => 10, 'low_stock_threshold' => 1, 'tracks_stock' => true, 'is_active' => true, 'warranty_days' => 30, 'uom' => 'piece']);
    Product::create(['sku' => 'PRINT-001', 'name' => 'Print service', 'price' => '5.00', 'stock' => 0, 'tracks_stock' => false, 'is_active' => true, 'warranty_days' => 0, 'uom' => 'page']);
    for ($number = 1; $number <= 21; $number++) {
        Product::create(['sku' => 'CABLE-'.$number, 'name' => 'Synthetic cable '.$number, 'price' => '20.00', 'stock' => 20, 'tracks_stock' => true, 'is_active' => true, 'warranty_days' => 0, 'uom' => 'piece']);
    }
    $sale = app(RecordSaleAction::class)->execute(['cart_items' => [['id' => $product->id, 'quantity' => 2]], 'discount' => '20.00', 'amount_paid' => '200.00', 'payment_method' => 'cash', 'customer_name' => 'Demo Purchaser'], $admin);
    if (! is_dir($directory)) {
        mkdir($directory, 0700, true);
    }
    $path = $directory.'/fixture-private.json';
    file_put_contents($path, json_encode(['synthetic' => true, 'tenant_id' => $id, 'domain' => $domain, 'email' => $tenant->email, 'password' => $password, 'receipt_id' => $sale->id], JSON_THROW_ON_ERROR));
    chmod($path, 0600);
} finally {
    tenancy()->end();
}
echo "Created one separate synthetic workflow review shop. Existing shops were not reset.\n";

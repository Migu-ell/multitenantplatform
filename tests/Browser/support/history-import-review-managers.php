<?php

declare(strict_types=1);

use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();

$fixturePath = storage_path('framework/testing/history-import/browser-fixture-private.json');
$fixture = json_decode(File::get($fixturePath), true, flags: JSON_THROW_ON_ERROR);
$tenantId = 'browser-history-import-20261006';
$domain = $tenantId.'.localhost';
$tenant = Tenant::query()->findOrFail($tenantId);
if (($fixture['synthetic'] ?? null) !== true
    || ($fixture['tenant_id'] ?? null) !== $tenantId
    || ($fixture['domain'] ?? null) !== $domain
    || $tenant->status !== 'active'
    || ! $tenant->domains()->where('domain', $domain)->exists()) {
    throw new LogicException('Expected the isolated synthetic historical-import browser fixture.');
}

tenancy()->initialize($tenant);
try {
    if (! Product::query()->where('sku', 'HISTORY-USB')->where('stock', 200)->exists()) {
        throw new LogicException('Synthetic history product is missing or its stock changed.');
    }
    $managers = DB::connection('tenant')->transaction(function (): array {
        $users = [];
        foreach (['desktop', 'mobile'] as $size) {
            $password = bin2hex(random_bytes(18));
            $user = User::query()->create([
                'name' => 'Synthetic history '.$size.' reviewer',
                'email' => 'history-'.$size.'-'.bin2hex(random_bytes(8)).'@history.example.test',
                'password' => $password,
                'role' => 'shop_admin',
                'is_active' => true,
            ]);
            $users[$size] = ['email' => $user->email, 'password' => $password];
        }

        return $users;
    });
} finally {
    tenancy()->end();
}

$privatePath = storage_path('framework/testing/history-import/review-managers-private.json');
File::put($privatePath, json_encode([
    'synthetic' => true,
    'tenant_id' => $tenantId,
    'domain' => $domain,
    'managers' => $managers,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
chmod($privatePath, 0600);
unset($managers);
echo "Prepared two fresh synthetic historical-import review managers.\n";

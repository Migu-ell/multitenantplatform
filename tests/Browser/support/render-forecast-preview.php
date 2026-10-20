<?php

declare(strict_types=1);

use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
app(BrowserFixtureManager::class)->assertSafe();
$outputPath = storage_path('framework/testing/forecast-next-preview.html');
tenancy()->initialize(Tenant::query()->findOrFail('browser-e2e'));
try {
    Auth::guard('web')->setUser(User::query()->where('role', 'shop_admin')->firstOrFail());
    $products = collect(range(1, 15))->map(fn (int $index): Product => (new Product([
        'name' => 'Synthetic stock item '.str_pad((string) $index, 2, '0', STR_PAD_LEFT), 'sku' => 'SYNTHETIC-STOCK-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
    ]))->forceFill(['id' => 991000 + $index]));
    $stockRows = $products->take(15)->map(function (Product $product, int $index): Product {
        $product->velocity = $index < 5 ? 75 : ($index < 10 ? 12 : 0);
        $product->fsi_class = $index < 5 ? 'Fast Moving' : ($index < 10 ? 'Slow Moving' : 'Dead Stock');

        return $product;
    });
    $html = view('tenant.analytics.index', [
        'forecastEnabled' => true,
        'tenantId' => 'browser-e2e',
        'pageSummary' => [
            ['label' => 'Sales Today', 'value' => '0', 'description' => 'Synthetic preview'],
            ['label' => 'Revenue Today', 'value' => '₱0.00', 'description' => 'Synthetic preview'],
            ['label' => 'Low Stock', 'value' => '0', 'description' => 'Synthetic preview'],
        ],
        'stockMovement' => new LengthAwarePaginator($stockRows, 35, 15, 1, ['path' => 'http://browser-e2e.localhost/analytics', 'pageName' => 'stock_page']),
        'stockCounts' => ['fast' => 10, 'slow' => 10, 'dead' => 15],
        'movementClass' => 'all', 'movementSearch' => '', 'movementPerPage' => 15, 'productSearch' => '',
    ])->render();
    file_put_contents($outputPath, $html);
    echo "Rendered synthetic forecast preview; no database writes.\n";
} finally {
    tenancy()->end();
}

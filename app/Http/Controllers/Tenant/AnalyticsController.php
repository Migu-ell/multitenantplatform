<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildShopAdminDashboardSnapshot;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\SaleItem;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AnalyticsController extends Controller
{
    private string $mlServiceUrl;

    public function __construct()
    {
        $this->mlServiceUrl = config('services.ml_service_url', 'http://localhost:8001');
    }

    public function index()
    {
        $tenantId = tenant('id');
        $forecastEnabled = (bool) config('services.ml_forecasting_enabled', true);

        $forecastableProducts = [];
        try {
            if ($forecastEnabled) {
                $response = Http::timeout(10)
                    ->withHeaders(['X-ML-Token' => config('services.ml_service_token')])
                    ->get("{$this->mlServiceUrl}/products/{$tenantId}");

                if ($response->successful()) {
                    $forecastableProducts = $response->json() ?? [];
                    if (! is_array($forecastableProducts)) {
                        $forecastableProducts = [];
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('ML products fetch failed.', ['exception' => $e::class]);
        }

        $forecastableProducts = $this->hydrateForecastableProducts($tenantId, $forecastableProducts);
        $hardwareForecastableProducts = array_values(array_filter(
            $forecastableProducts,
            fn ($product) => ! empty($product['is_hardware'])
        ));

        $fsiData = $this->getFSIData($tenantId);

        return view('tenant.analytics.index', compact(
            'forecastableProducts',
            'hardwareForecastableProducts',
            'fsiData',
            'forecastEnabled',
            'tenantId'
        ));
    }

    public function forecast(Request $request)
    {
        if (! config('services.ml_forecasting_enabled', true)) {
            return response()->json(['error' => 'Forecasting is currently unavailable.'], 503);
        }

        $validated = $request->validate([
            'product_id' => 'required',
        ]);

        $tenantId = tenant('id');
        $productId = $validated['product_id'];

        try {
            $response = Http::timeout(120)
                ->withHeaders(['X-ML-Token' => config('services.ml_service_token')])
                ->get("{$this->mlServiceUrl}/forecast/{$tenantId}/{$productId}");

            if ($response->failed()) {
                return response()->json(['error' => 'Forecast failed'], 500);
            }

            return response()->json($response->json());
        } catch (\Throwable $e) {
            Log::warning('ML forecast failed.', ['exception' => $e::class]);

            return response()->json(['error' => 'Forecast failed'], 500);
        }
    }

    private function getFSIData(string $tenantId): array
    {
        $startDate = CarbonImmutable::now(BuildShopAdminDashboardSnapshot::TIME_ZONE)
            ->subDays(30)->startOfDay()->utc();

        $soldByProduct = SaleItem::whereHas('sale', function ($query) use ($startDate) {
            $query->occurredFrom($startDate);
        })
            ->selectRaw('product_id, SUM(quantity) as units_sold')
            ->groupBy('product_id')
            ->pluck('units_sold', 'product_id');

        $products = Product::orderBy('name')
            ->get()
            ->map(function ($product) use ($soldByProduct) {
                $velocity = (int) ($soldByProduct[$product->id] ?? 0);
                $product->velocity = $velocity;
                $product->fsi_class = match (true) {
                    $velocity >= 50 => 'Fast Moving',
                    $velocity > 0 => 'Slow Moving',
                    default => 'Dead Stock',
                };

                return $product;
            });

        return [
            'fast' => $products->where('fsi_class', 'Fast Moving')->values(),
            'slow' => $products->where('fsi_class', 'Slow Moving')->values(),
            'dead' => $products->where('fsi_class', 'Dead Stock')->values(),
        ];
    }

    private function hydrateForecastableProducts(string $tenantId, array $forecastableProducts): array
    {
        $productIds = collect($forecastableProducts)
            ->pluck('id')
            ->filter()
            ->unique()
            ->values();

        if ($productIds->isEmpty()) {
            return $forecastableProducts;
        }

        $productMap = Product::whereIn('id', $productIds)
            ->with('category')
            ->get()
            ->keyBy('id');

        return collect($forecastableProducts)
            ->map(function ($product) use ($productMap) {
                $id = $product['id'] ?? null;
                $local = $id ? $productMap->get($id) : null;
                $categoryName = $local?->category?->name;
                $productName = $product['name'] ?? $local?->name ?? '';

                $product['category_name'] = $categoryName;
                $product['is_hardware'] = $this->isHardwareCategory($categoryName)
                    || $this->looksLikeHardwareProduct($productName);

                return $product;
            })
            ->values()
            ->all();
    }

    private function isHardwareCategory(?string $categoryName): bool
    {
        if (! $categoryName) {
            return false;
        }

        $name = strtolower($categoryName);

        return str_contains($name, 'computer parts')
            || str_contains($name, 'printer - ink')
            || str_contains($name, 'accessories')
            || str_contains($name, 'ink');
    }

    private function looksLikeHardwareProduct(string $productName): bool
    {
        $haystack = strtolower($productName);

        return Str::contains($haystack, [
            'ssd', 'hdd', 'nvme', 'm.2',
            'cpu', 'processor', 'ryzen', 'intel',
            'ram', 'ddr', 'memory',
            'mobo', 'motherboard',
            'psu', 'power supply',
            'gpu', 'graphics', 'video card',
            'monitor', 'router', 'switch',
            'mouse', 'keyboard', 'headset', 'speaker',
            'ink', 'cartridge',
            'adapter', 'converter', 'cable',
            'ups', 'avr', 'cooler',
        ]);
    }
}

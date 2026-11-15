<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildShopAdminDashboardSnapshot;
use App\Http\Controllers\Controller;
use App\Jobs\PrepareForecastBatch;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\Forecasting\ForecastCache;
use App\Support\Tenancy\StockMovementThreshold;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AnalyticsController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'product_q' => ['nullable', 'string', 'max:100'],
            'movement_q' => ['nullable', 'string', 'max:100'],
            'movement' => ['nullable', 'string', Rule::in(['all', 'fast', 'slow', 'dead'])],
            'reorder_q' => ['nullable', 'string', 'max:100'],
            'reorder' => ['nullable', 'string', Rule::in(['all', 'out', 'reorder', 'above'])],
        ]);

        $tenantId = tenant('id');
        $forecastEnabled = config('services.ml_forecasting_enabled', false) === true;
        $productSearch = '';
        $forecastableProducts = [];
        $hardwareForecastableProducts = [];
        $movementClass = (string) $request->query('movement', 'all');
        $movementSearch = trim((string) $request->query('movement_q', ''));
        $requestedPerPage = (string) $request->query('movement_per_page', '15');
        $movementPerPage = in_array($requestedPerPage, ['10', '15', '25', '50'], true) ? (int) $requestedPerPage : 15;
        $movementThreshold = StockMovementThreshold::current();
        [$stockMovement, $stockCounts] = $this->stockMovement($movementClass, $movementSearch, $movementPerPage, $movementThreshold);
        $reorderClass = (string) $request->query('reorder', 'all');
        $reorderSearch = trim((string) $request->query('reorder_q', ''));
        $requestedReorderPerPage = (string) $request->query('reorder_per_page', '15');
        $reorderPerPage = in_array($requestedReorderPerPage, ['10', '15', '25', '50'], true) ? (int) $requestedReorderPerPage : 15;
        [$reorderProducts, $reorderCounts] = $this->reorderProducts($reorderClass, $reorderSearch, $reorderPerPage);

        return view('tenant.analytics.index', compact(
            'forecastableProducts', 'hardwareForecastableProducts', 'forecastEnabled', 'tenantId',
            'productSearch', 'stockMovement', 'stockCounts', 'movementClass', 'movementSearch', 'movementPerPage', 'movementThreshold',
            'reorderProducts', 'reorderCounts', 'reorderClass', 'reorderSearch', 'reorderPerPage',
        ));
    }

    public function forecast(Request $request, ForecastCache $cache)
    {
        if (config('services.ml_forecasting_enabled', false) !== true) {
            return response()->json(['error' => 'Forecasting is currently unavailable.'], 503);
        }
        abort_unless($request->user()?->role === 'shop_admin', 403);
        abort_unless($request->isMethod('post'), 405);
        try {
            $store = $cache->store();
            $tenantId = (string) tenant('id');
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $targetDate = CarbonImmutable::now('Asia/Manila')->toDateString();
                $revision = $cache->revision($tenantId);
                $batchId = $cache->batchId($tenantId, $targetDate, $revision);
                $key = $cache->batchKey($batchId);
                $state = [
                    'status' => 'pending', 'tenant_id' => $tenantId, 'revision' => $revision,
                    'batch_id' => $batchId, 'status_url' => route('app.analytics.forecast.status', $batchId),
                    'target_date' => $targetDate, 'history_end' => null, 'generated_at' => null,
                    'horizon' => ForecastCache::HORIZON,
                    'forecast_end_date' => CarbonImmutable::parse($targetDate)->addDays(ForecastCache::HORIZON - 1)->toDateString(),
                    'progress' => ['total' => 0, 'completed' => 0, 'unavailable' => 0], 'products' => [],
                ];
                $state = $store->lock('batch-submit:'.$batchId, 10)->block(5, function () use ($cache, $store, $key, $state, $tenantId, $batchId, $revision, $targetDate): array {
                    $existing = $store->get($key);
                    if (($existing['status'] ?? null) === 'unavailable') {
                        $store->forget($key);
                        $existing = null;
                    }
                    if ($existing !== null) {
                        return $existing;
                    }
                    if ($store->add($key, $state, $cache->expiresAt($targetDate, 3600))) {
                        try {
                            PrepareForecastBatch::dispatch($tenantId, $batchId, $revision, $targetDate);
                        } catch (\Throwable $exception) {
                            $store->forget($key);
                            throw $exception;
                        }
                    }

                    return $store->get($key) ?? $state;
                });

                if ($cache->isCurrentDay($targetDate) && $cache->revision($tenantId) === $revision) {
                    return $this->batchResponse($state);
                }
            }
            throw new \RuntimeException('Forecast date or history changed during submission.');
        } catch (\Throwable $exception) {
            Log::warning('Forecast dispatch unavailable.', ['exception' => $exception::class]);

            return response()->json(['error' => 'Forecasting is currently unavailable.'], 503);
        }
    }

    public function forecastStatus(string $batchId, ForecastCache $cache)
    {
        if (config('services.ml_forecasting_enabled', false) !== true) {
            return response()->json(['error' => 'Forecasting is currently unavailable.'], 503);
        }
        abort_unless(preg_match('/^[a-f0-9]{64}$/', $batchId) === 1, 404);
        try {
            $state = $cache->store()->get($cache->batchKey($batchId));
            abort_unless(is_array($state) && ($state['tenant_id'] ?? null) === (string) tenant('id')
                && ($state['revision'] ?? null) === $cache->revision((string) tenant('id'))
                && ($state['target_date'] ?? null) === CarbonImmutable::now('Asia/Manila')->toDateString()
                && ($state['horizon'] ?? null) === ForecastCache::HORIZON, 404);

            return $this->batchResponse($state);
        } catch (HttpException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            Log::warning('Forecast status unavailable.', ['exception' => $exception::class]);

            return response()->json(['error' => 'Forecasting is currently unavailable.'], 503);
        }
    }

    private function batchResponse(?array $state)
    {
        if ($state === null) {
            return response()->json(['error' => 'Forecasting is currently unavailable.'], 503);
        }
        $status = $state['status'] ?? 'unavailable';
        unset($state['tenant_id'], $state['revision']);

        return response()->json($state, $status === 'complete' ? 200 : ($status === 'pending' ? 202 : 503))
            ->header('Cache-Control', 'no-store, private');
    }

    private function stockMovement(string $movementClass, string $movementSearch, int $perPage, int $threshold): array
    {
        $now = CarbonImmutable::now('UTC');
        $startDate = $now->setTimezone(BuildShopAdminDashboardSnapshot::TIME_ZONE)
            ->subDays(30)->startOfDay()->utc();
        $salesInPeriod = Sale::query()->select('sales.id')->occurredBetween($startDate, $now);
        $soldByProduct = SaleItem::query()
            ->selectRaw('sale_items.product_id, SUM(sale_items.quantity) as units_sold')
            ->whereNotNull('sale_items.product_id')
            ->whereIn('sale_items.sale_id', $salesInPeriod)
            ->groupBy('sale_items.product_id');

        $velocitySql = 'COALESCE(sold.units_sold, 0)';
        $base = Product::query()
            ->where('products.is_active', true)
            ->where('products.is_draft', false)
            ->where('products.tracks_stock', true)
            ->leftJoinSub($soldByProduct, 'sold', 'sold.product_id', '=', 'products.id');

        $totals = (clone $base)
            ->selectRaw("SUM(CASE WHEN {$velocitySql} >= ? THEN 1 ELSE 0 END) as fast_count", [$threshold])
            ->selectRaw("SUM(CASE WHEN {$velocitySql} > 0 AND {$velocitySql} < ? THEN 1 ELSE 0 END) as slow_count", [$threshold])
            ->selectRaw("SUM(CASE WHEN {$velocitySql} <= 0 THEN 1 ELSE 0 END) as dead_count")
            ->first();
        $stockCounts = [
            'fast' => (int) $totals->fast_count,
            'slow' => (int) $totals->slow_count,
            'dead' => (int) $totals->dead_count,
        ];

        $stockMovement = $base
            ->select(['products.id', 'products.name', 'products.sku'])
            ->selectRaw("{$velocitySql} as velocity")
            ->when($movementSearch !== '', function ($query) use ($movementSearch): void {
                $term = '%'.$movementSearch.'%';
                $query->where(fn ($matches) => $matches->where('products.name', 'like', $term)
                    ->orWhere('products.sku', 'like', $term));
            })
            ->when($movementClass === 'fast', fn ($query) => $query->whereRaw("{$velocitySql} >= ?", [$threshold]))
            ->when($movementClass === 'slow', fn ($query) => $query->whereRaw("{$velocitySql} > 0 AND {$velocitySql} < ?", [$threshold]))
            ->when($movementClass === 'dead', fn ($query) => $query->whereRaw("{$velocitySql} <= 0"))
            ->orderBy('products.name')
            ->orderBy('products.id')
            ->paginate($perPage, ['*'], 'stock_page')
            ->withQueryString()
            ->fragment('stock-movement')
            ->through(function (Product $product) use ($threshold): Product {
                $product->velocity = (int) $product->velocity;
                $product->fsi_class = match (true) {
                    $product->velocity >= $threshold => 'Fast Moving',
                    $product->velocity > 0 => 'Slow Moving',
                    default => 'Dead Stock',
                };

                return $product;
            });

        return [$stockMovement, $stockCounts];
    }

    private function reorderProducts(string $class, string $search, int $perPage): array
    {
        $base = Product::query()->where('is_active', true)->where('is_draft', false)->where('tracks_stock', true);
        $totals = (clone $base)
            ->selectRaw('COUNT(*) AS total_count')
            ->selectRaw('SUM(CASE WHEN stock <= 0 THEN 1 ELSE 0 END) AS out_count')
            ->selectRaw('SUM(CASE WHEN stock > 0 AND stock <= low_stock_threshold THEN 1 ELSE 0 END) AS reorder_count')
            ->selectRaw('SUM(CASE WHEN stock > low_stock_threshold AND stock > 0 THEN 1 ELSE 0 END) AS above_count')
            ->first();
        $counts = [
            'all' => (int) $totals->total_count,
            'out' => (int) $totals->out_count,
            'reorder' => (int) $totals->reorder_count,
            'above' => (int) $totals->above_count,
        ];

        $products = $base
            ->select(['id', 'name', 'sku', 'stock', 'low_stock_threshold'])
            ->when($search !== '', function ($query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(fn ($matches) => $matches->where('name', 'like', $term)
                    ->orWhere('sku', 'like', $term));
            })
            ->when($class === 'out', fn ($query) => $query->where('stock', '<=', 0))
            ->when($class === 'reorder', fn ($query) => $query->where('stock', '>', 0)->whereColumn('stock', '<=', 'low_stock_threshold'))
            ->when($class === 'above', fn ($query) => $query->where('stock', '>', 0)->whereColumn('stock', '>', 'low_stock_threshold'))
            ->orderByRaw('CASE WHEN stock <= 0 THEN 0 WHEN stock <= low_stock_threshold THEN 1 ELSE 2 END')
            ->orderBy('name')->orderBy('id')
            ->paginate($perPage, ['*'], 'reorder_page')
            ->withQueryString()->fragment('reorder-alerts');

        return [$products, $counts];
    }
}

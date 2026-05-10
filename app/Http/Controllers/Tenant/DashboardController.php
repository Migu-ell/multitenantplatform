<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Models\RepairJob;
use App\Models\Customer;
use Illuminate\Support\Carbon;

class DashboardController extends Controller
{
    public function index()
    {
        $tenantId = tenant('id');
        $startDate = Carbon::now()->subDays(29)->startOfDay();

        $salesByDay = Sale::where('tenant_id', $tenantId)
            ->whereDate('created_at', '>=', $startDate)
            ->selectRaw('DATE(created_at) as date, SUM(total_amount) as total')
            ->groupBy('date')
            ->pluck('total', 'date');

        $salesChartDays = [];
        $salesChartData = [];

        for ($i = 0; $i < 30; $i++) {
            $date = $startDate->copy()->addDays($i);
            $key = $date->format('Y-m-d');
            $salesChartDays[] = $date->format('M d');
            $salesChartData[] = (float) ($salesByDay[$key] ?? 0);
        }

        return view('app.dashboard', [
            'todaySales' => Sale::where('tenant_id', $tenantId)
                ->whereDate('created_at', today())
                ->sum('total_amount'),
            'totalProducts' => Product::where('tenant_id', $tenantId)->count(),
            'lowStockCount' => Product::where('tenant_id', $tenantId)
                ->whereColumn('stock', '<=', 'low_stock_threshold')
                ->count(),
            'pendingRepairs' => RepairJob::where('tenant_id', $tenantId)
                ->where('status', 'pending')
                ->count(),
            'totalCustomers' => Customer::where('tenant_id', $tenantId)->count(),
            'salesChartDays' => $salesChartDays,
            'salesChartData' => $salesChartData,
        ]);
    }
}
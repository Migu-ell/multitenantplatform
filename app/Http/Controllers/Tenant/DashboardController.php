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
        $user = auth()->user();
        $role = $user->role;

        $monthInput = request('month');
        try {
            $monthDate = $monthInput
                ? Carbon::createFromFormat('Y-m', $monthInput)->startOfMonth()
                : Carbon::now()->startOfMonth();
        } catch (\Throwable $e) {
            $monthDate = Carbon::now()->startOfMonth();
        }

        $monthStart = $monthDate->copy()->startOfMonth();
        $monthEnd = $monthDate->copy()->endOfMonth();
        $selectedMonth = $monthDate->format('Y-m');
        $selectedMonthLabel = $monthDate->format('F Y');

        $monthOptions = [];
        for ($i = 0; $i < 12; $i++) {
            $date = Carbon::now()->startOfMonth()->subMonths($i);
            $monthOptions[] = [
                'value' => $date->format('Y-m'),
                'label' => $date->format('F Y'),
            ];
        }

        $todaySales = 0;
        $todaySalesLabel = "Today's Sales";
        $salesChartDays = [];
        $salesChartData = [];
        $cashierTotalSales = 0;
        $cashierTransactionCount = 0;
        $totalProducts = 0;
        $lowStockCount = 0;
        $pendingRepairs = 0;
        $totalCustomers = 0;
        $technicianAssignedRepairs = 0;
        $technicianInProgressRepairs = 0;
        $technicianCompletedRepairs = 0;

        if (in_array($role, ['shop_admin', 'cashier'], true)) {
            $salesQuery = Sale::where('tenant_id', $tenantId);

            if ($role === 'cashier') {
                $salesQuery->where('cashier_id', $user->id);
            }

            $todaySales = (clone $salesQuery)
                ->whereDate('created_at', today())
                ->sum('total_amount');

            if ($todaySales == 0) {
                $latestSaleAt = (clone $salesQuery)->max('created_at');

                if ($latestSaleAt) {
                    $latestDate = Carbon::parse($latestSaleAt);
                    $todaySales = (clone $salesQuery)
                        ->whereDate('created_at', $latestDate->toDateString())
                        ->sum('total_amount');
                    $todaySalesLabel = 'Latest Sales (' . $latestDate->format('M d') . ')';
                }
            }

            $salesByDay = (clone $salesQuery)
                ->whereBetween('created_at', [$monthStart, $monthEnd])
                ->selectRaw('DATE(created_at) as date, SUM(total_amount) as total')
                ->groupBy('date')
                ->pluck('total', 'date');

            $daysInMonth = $monthStart->daysInMonth;
            for ($i = 0; $i < $daysInMonth; $i++) {
                $date = $monthStart->copy()->addDays($i);
                $key = $date->format('Y-m-d');
                $salesChartDays[] = $date->format('M d');
                $salesChartData[] = (float) ($salesByDay[$key] ?? 0);
            }

            if ($role === 'cashier') {
                $cashierTotalSales = (clone $salesQuery)->sum('total_amount');
                $cashierTransactionCount = (clone $salesQuery)->count();
            }
        }

        if ($role === 'shop_admin') {
            $totalProducts = Product::where('tenant_id', $tenantId)->count();
            $lowStockCount = Product::where('tenant_id', $tenantId)
                ->whereColumn('stock', '<=', 'low_stock_threshold')
                ->count();
            $pendingRepairs = RepairJob::where('tenant_id', $tenantId)
                ->where('status', 'pending')
                ->count();
            $totalCustomers = Customer::where('tenant_id', $tenantId)->count();
        }

        if ($role === 'technician') {
            $repairQuery = RepairJob::where('tenant_id', $tenantId)
                ->where('technician_id', $user->id);

            $technicianAssignedRepairs = (clone $repairQuery)->count();
            $technicianInProgressRepairs = (clone $repairQuery)
                ->where('status', 'in_progress')
                ->count();
            $technicianCompletedRepairs = (clone $repairQuery)
                ->whereIn('status', ['completed', 'released'])
                ->count();
        }

        return view('app.dashboard', [
            'todaySales' => $todaySales,
            'todaySalesLabel' => $todaySalesLabel,
            'totalProducts' => $totalProducts,
            'lowStockCount' => $lowStockCount,
            'pendingRepairs' => $pendingRepairs,
            'totalCustomers' => $totalCustomers,
            'salesChartDays' => $salesChartDays,
            'salesChartData' => $salesChartData,
            'monthOptions' => $monthOptions,
            'selectedMonth' => $selectedMonth,
            'selectedMonthLabel' => $selectedMonthLabel,
            'cashierTotalSales' => $cashierTotalSales,
            'cashierTransactionCount' => $cashierTransactionCount,
            'technicianAssignedRepairs' => $technicianAssignedRepairs,
            'technicianInProgressRepairs' => $technicianInProgressRepairs,
            'technicianCompletedRepairs' => $technicianCompletedRepairs,
        ]);
    }
}
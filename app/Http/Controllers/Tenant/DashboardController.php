<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildShopAdminDashboardSnapshot;
use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\Sale;
use Illuminate\Support\Carbon;

class DashboardController extends Controller
{
    public function index(BuildShopAdminDashboardSnapshot $buildShopAdminSnapshot, BuildTenantPageSummary $buildPageSummary)
    {
        $user = auth()->user();
        $role = $user->role;

        if ($role === 'inventory_clerk') {
            return redirect()->route('app.products.index');
        }
        if ($role === 'technician' && ! tenant()->allowsRepairs()) {
            return view('app.dashboards.repairs-unavailable');
        }

        $monthInput = request('month');
        try {
            $monthDate = $monthInput
                ? Carbon::createFromFormat('!Y-m', $monthInput, BuildShopAdminDashboardSnapshot::TIME_ZONE)->startOfMonth()
                : Carbon::now(BuildShopAdminDashboardSnapshot::TIME_ZONE)->startOfMonth();
        } catch (\Throwable $e) {
            $monthDate = Carbon::now(BuildShopAdminDashboardSnapshot::TIME_ZONE)->startOfMonth();
        }

        $monthStart = $monthDate->copy()->startOfMonth();
        $monthEnd = $monthDate->copy()->addMonth()->startOfMonth();
        $selectedMonth = $monthDate->format('Y-m');
        $selectedMonthLabel = $monthDate->format('F Y');

        $monthOptions = [];
        for ($i = 0; $i < 12; $i++) {
            $date = Carbon::now(BuildShopAdminDashboardSnapshot::TIME_ZONE)->startOfMonth()->subMonths($i);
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
        $ongoingRepairJobs = 0;
        $totalCustomers = 0;
        $technicianAssignedRepairs = 0;
        $technicianInProgressRepairs = 0;
        $technicianReadyPickupRepairs = 0;
        $technicianCompletedRepairs = 0;
        $repairStatusCounts = [
            'pending' => 0,
            'in_progress' => 0,
            'released' => 0,
            'completed' => 0,
        ];
        $assignedRepairJobs = collect();
        $newAssignmentsCount = 0;
        $activityLog = collect();
        $shopAdminSnapshot = null;

        if (in_array($role, ['shop_admin', 'cashier'], true)) {
            $salesQuery = Sale::query();

            if ($role === 'cashier') {
                $salesQuery->where('cashier_id', $user->id);

                $today = Carbon::now(BuildShopAdminDashboardSnapshot::TIME_ZONE);
                $todaySales = (clone $salesQuery)
                    ->occurredBetween($today->copy()->startOfDay()->utc(), $today->copy()->addDay()->startOfDay()->utc())
                    ->sum('total_amount');

                if ($todaySales == 0) {
                    $latestSale = (clone $salesQuery)->latestOccurrence()->first(['occurred_at', 'created_at']);
                    if (($latestSaleAt = $latestSale?->saleTime()) !== null) {
                        $latestDate = $latestSaleAt->setTimezone(BuildShopAdminDashboardSnapshot::TIME_ZONE);
                        $todaySales = (clone $salesQuery)
                            ->occurredBetween(
                                $latestDate->startOfDay()->utc(),
                                $latestDate->addDay()->startOfDay()->utc(),
                            )
                            ->sum('total_amount');
                        $todaySalesLabel = 'Latest Sales ('.$latestDate->format('M d').')';
                    }
                }
            }

            $salesTable = (new Sale)->getTable();
            $salesByDay = (clone $salesQuery)
                ->occurredBetween($monthStart->copy()->utc(), $monthEnd->copy()->utc())
                ->selectRaw("DATE(DATE_ADD(COALESCE({$salesTable}.occurred_at, {$salesTable}.created_at), INTERVAL 8 HOUR)) as date, SUM(total_amount) as total")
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
            $shopAdminSnapshot = $buildShopAdminSnapshot->execute();
            $todaySales = $shopAdminSnapshot['data']['sales_today']['amount'];
            $totalProducts = Product::count();
            $lowStockCount = $shopAdminSnapshot['data']['queues']['low_stock_product_count'];
            $ongoingRepairJobs = $shopAdminSnapshot['data']['queues']['ongoing_repair_count'] ?? null;
            $totalCustomers = Customer::count();
        }

        if ($role === 'technician') {
            $repairQuery = RepairJob::where('technician_id', $user->id);

            $technicianAssignedRepairs = (clone $repairQuery)->count();
            $technicianInProgressRepairs = (clone $repairQuery)
                ->where('status', 'in_progress')
                ->count();
            $technicianReadyPickupRepairs = (clone $repairQuery)
                ->where('status', 'released')
                ->count();
            $technicianCompletedRepairs = (clone $repairQuery)
                ->where('status', 'completed')
                ->count();

            $repairStatusCounts = [
                'pending' => (clone $repairQuery)->where('status', 'pending')->count(),
                'in_progress' => (clone $repairQuery)->where('status', 'in_progress')->count(),
                'released' => (clone $repairQuery)->where('status', 'released')->count(),
                'completed' => (clone $repairQuery)->where('status', 'completed')->count(),
            ];

            $assignedRepairJobs = (clone $repairQuery)
                ->with(['customer'])
                ->latest()
                ->limit(8)
                ->get();

            $newAssignmentsCount = RepairJob::where('technician_id', $user->id)
                ->where('created_at', '>=', now()->subDay())
                ->count();

            $statusLabels = [
                'pending' => 'Pending',
                'in_progress' => 'In progress',
                'released' => 'For release',
                'completed' => 'Completed',
            ];

            $activityLog = RepairJob::where('technician_id', $user->id)
                ->latest('updated_at')
                ->limit(6)
                ->get()
                ->map(function ($job) use ($statusLabels) {
                    return [
                        'job_id' => $job->id,
                        'device' => $job->device,
                        'status_label' => $statusLabels[$job->status] ?? ucfirst(str_replace('_', ' ', $job->status)),
                        'note' => 'Current status: '.($statusLabels[$job->status] ?? ucfirst(str_replace('_', ' ', $job->status))),
                        'updated_at' => $job->updated_at->format('M d, H:i'),
                    ];
                });
        }

        if ($role === 'cashier') {
            $pageSummary = $buildPageSummary->forPage('dashboard', $user, $monthStart->toImmutable());
            $recentTransactions = (clone $salesQuery)
                ->with(['customer', 'items'])
                ->latestOccurrence()
                ->limit(8)
                ->get();

            return view('app.dashboards.cashier', [
                'todaySales' => $todaySales,
                'todaySalesLabel' => $todaySalesLabel,
                'salesChartDays' => $salesChartDays,
                'salesChartData' => $salesChartData,
                'monthOptions' => $monthOptions,
                'selectedMonth' => $selectedMonth,
                'selectedMonthLabel' => $selectedMonthLabel,
                'cashierTotalSales' => $cashierTotalSales,
                'cashierTransactionCount' => $cashierTransactionCount,
                'recentTransactions' => $recentTransactions,
                'pageSummary' => $pageSummary,
            ]);
        }

        if ($role === 'technician') {
            $pageSummary = $buildPageSummary->forPage('repairs', $user);

            return view('app.dashboards.technician', [
                'technicianAssignedRepairs' => $technicianAssignedRepairs,
                'technicianInProgressRepairs' => $technicianInProgressRepairs,
                'technicianReadyPickupRepairs' => $technicianReadyPickupRepairs,
                'technicianCompletedRepairs' => $technicianCompletedRepairs,
                'repairStatusCounts' => $repairStatusCounts,
                'assignedRepairJobs' => $assignedRepairJobs,
                'newAssignmentsCount' => $newAssignmentsCount,
                'activityLog' => $activityLog,
                'pageSummary' => $pageSummary,
            ]);
        }

        $recentTransactions = collect($shopAdminSnapshot['data']['recent_sales']);

        $lowStockProducts = Product::where('tracks_stock', true)->where('is_draft', false)->where('is_active', true)->whereColumn('stock', '<=', 'low_stock_threshold')
            ->orderBy('stock', 'asc')
            ->limit(6)
            ->get();

        return view('app.dashboard', [
            'pageSummary' => $buildPageSummary->forPage('dashboard', $user, $monthStart->toImmutable()),
            'todaySales' => $todaySales,
            'todaySalesLabel' => $todaySalesLabel,
            'totalProducts' => $totalProducts,
            'lowStockCount' => $lowStockCount,
            'ongoingRepairJobs' => $ongoingRepairJobs,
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
            'technicianReadyPickupRepairs' => $technicianReadyPickupRepairs,
            'technicianCompletedRepairs' => $technicianCompletedRepairs,
            'repairStatusCounts' => $repairStatusCounts,
            'assignedRepairJobs' => $assignedRepairJobs,
            'newAssignmentsCount' => $newAssignmentsCount,
            'activityLog' => $activityLog,
            'recentTransactions' => $recentTransactions,
            'lowStockProducts' => $lowStockProducts,
            'dashboardSnapshot' => $shopAdminSnapshot,
        ]);
    }
}

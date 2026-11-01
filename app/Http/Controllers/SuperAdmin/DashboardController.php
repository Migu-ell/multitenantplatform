<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Carbon\CarbonImmutable;

class DashboardController extends Controller
{
    public function index()
    {
        $recentTenants = Tenant::latest()->limit(6)->get();

        $currentMonth = CarbonImmutable::now('Asia/Manila')->startOfMonth();
        $firstMonth = $currentMonth->subMonths(11);
        // Stored timestamps are UTC; group them by the shop's Manila calendar month.
        $tenantTrends = Tenant::where('created_at', '>=', $firstMonth->utc())
            ->where('created_at', '<', $currentMonth->addMonth()->utc())
            ->selectRaw("DATE_FORMAT(DATE_ADD(created_at, INTERVAL 8 HOUR), '%Y-%m') as month, COUNT(*) as total")
            ->groupBy('month')
            ->pluck('total', 'month');
        $months = collect(range(0, 11))->map(fn ($offset) => $firstMonth->addMonths($offset));

        return view('super-admin.dashboard', [
            'totalTenants' => Tenant::count(),
            'activeTenants' => Tenant::where('status', 'active')->count(),
            'inactiveTenants' => Tenant::where('status', 'inactive')->count(),
            'newTenants' => Tenant::where('created_at', '>=', $currentMonth->utc())
                ->where('created_at', '<', $currentMonth->addMonth()->utc())->count(),
            'recentTenants' => $recentTenants,
            'chartLabels' => $months->map(fn ($month) => $month->format('M Y'))->all(),
            'chartValues' => $months->map(fn ($month) => (int) $tenantTrends->get($month->format('Y-m'), 0))->all(),
        ]);
    }
}

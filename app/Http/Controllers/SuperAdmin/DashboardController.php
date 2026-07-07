<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;

class DashboardController extends Controller
{
    public function index()
    {
        $recentTenants = Tenant::latest()->limit(6)->get();

        $tenantTrends = Tenant::where('created_at', '>=', now()->subDays(7))
            ->selectRaw('DATE(created_at) as date, COUNT(*) as total')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        return view('super-admin.dashboard', [
            'totalTenants' => Tenant::count(),
            'activeTenants' => Tenant::where('status', 'active')->count(),
            'inactiveTenants' => Tenant::where('status', 'inactive')->count(),
            'newTenants' => Tenant::where('created_at', '>=', now()->subDays(7))->count(),
            'recentTenants' => $recentTenants,
            'chartLabels' => $tenantTrends->pluck('date')->map(fn ($date) => \Carbon\Carbon::parse($date)->format('M d'))->toArray(),
            'chartValues' => $tenantTrends->pluck('total')->toArray(),
        ]);
    }
}

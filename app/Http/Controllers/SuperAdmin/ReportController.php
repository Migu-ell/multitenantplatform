<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ReportController extends Controller
{
    public function index(Request $request)
    {
        $tenantOptions = Tenant::orderBy('shop_name')->get(['id', 'shop_name']);

        $tenants = Tenant::query()
            ->when($request->tenant_id, fn ($query, $tenantId) => $query->where('id', $tenantId))
            ->when($request->status, fn ($query, $status) => $query->where('status', $status))
            ->with('domains')
            ->get();

        $activityLogs = $tenants
            ->flatMap(function (Tenant $tenant) {
                $logs = collect([
                    [
                        'occurred_at' => $tenant->created_at,
                        'tenant_id' => $tenant->id,
                        'tenant_name' => $tenant->shop_name,
                        'owner_name' => $tenant->owner_name,
                        'email' => $tenant->email,
                        'status' => $tenant->status,
                        'action' => 'Tenant registered',
                        'details' => 'Workspace request was created for ' . $tenant->owner_name . '.',
                        'icon' => 'fa-store',
                        'tone' => 'cyan',
                    ],
                    [
                        'occurred_at' => $tenant->updated_at,
                        'tenant_id' => $tenant->id,
                        'tenant_name' => $tenant->shop_name,
                        'owner_name' => $tenant->owner_name,
                        'email' => $tenant->email,
                        'status' => $tenant->status,
                        'action' => $tenant->status === 'active' ? 'Tenant active' : 'Tenant inactive',
                        'details' => 'Current workspace status is ' . ucfirst($tenant->status) . '.',
                        'icon' => $tenant->status === 'active' ? 'fa-check' : 'fa-pause',
                        'tone' => $tenant->status === 'active' ? 'emerald' : 'slate',
                    ],
                ]);

                if ($tenant->updated_at && $tenant->created_at && $tenant->updated_at->greaterThan($tenant->created_at->copy()->addMinute())) {
                    $logs->push([
                        'occurred_at' => $tenant->updated_at,
                        'tenant_id' => $tenant->id,
                        'tenant_name' => $tenant->shop_name,
                        'owner_name' => $tenant->owner_name,
                        'email' => $tenant->email,
                        'status' => $tenant->status,
                        'action' => 'Tenant profile updated',
                        'details' => 'Tenant contact, ownership, domain, or platform details were recently updated.',
                        'icon' => 'fa-pen',
                        'tone' => 'amber',
                    ]);
                }

                return $logs;
            })
            ->when($request->q, function ($logs, $search) {
                $needle = Str::lower($search);

                return $logs->filter(function ($log) use ($needle) {
                    return Str::contains(Str::lower(implode(' ', [
                        $log['tenant_id'],
                        $log['tenant_name'],
                        $log['owner_name'],
                        $log['email'],
                        $log['status'],
                        $log['action'],
                        $log['details'],
                    ])), $needle);
                });
            })
            ->sortByDesc('occurred_at')
            ->values();

        $tenantsByStatus = Tenant::selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->get();

        return view('super-admin.reports.index', [
            'activityLogs' => $activityLogs,
            'tenantOptions' => $tenantOptions,
            'tenantsByStatus' => $tenantsByStatus,
            'totalTenants' => Tenant::count(),
            'activeTenants' => Tenant::where('status', 'active')->count(),
            'inactiveTenants' => Tenant::where('status', 'inactive')->count(),
        ]);
    }

    public function export()
    {
        return redirect()->route('admin.reports.index')
            ->with('success', 'Report export is not yet implemented.');
    }
}

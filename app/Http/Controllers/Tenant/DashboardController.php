<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Models\RepairJob;
use App\Models\Customer;

class DashboardController extends Controller
{
    public function index()
    {
        $stats = [
            'total_products'    => Product::where('tenant_id', tenant('id'))->count(),
            'low_stock'         => Product::where('tenant_id', tenant('id'))
                                    ->whereColumn('stock', '<=', 'low_stock_threshold')
                                    ->count(),
            'total_customers'   => Customer::where('tenant_id', tenant('id'))->count(),
            'pending_repairs'   => RepairJob::where('tenant_id', tenant('id'))
                                    ->where('status', 'pending')
                                    ->count(),
            'todays_sales'      => Sale::where('tenant_id', tenant('id'))
                                    ->whereDate('created_at', today())
                                    ->sum('total_amount'),
        ];

        return view('tenant.dashboard', compact('stats'));
    }
}
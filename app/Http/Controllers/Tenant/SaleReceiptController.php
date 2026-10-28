<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

final class SaleReceiptController extends Controller
{
    public function __invoke(Sale $sale): View
    {
        Gate::authorize('view', $sale);

        return view('app.sales.receipt', [
            'sale' => $sale->loadMissing(['items', 'cashier']),
            'shop' => tenant(),
        ]);
    }
}

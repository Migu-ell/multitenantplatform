<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Services\Receipts\ReceiptPdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class SaleReceiptPdfController extends Controller
{
    public function __invoke(Sale $sale, ReceiptPdf $receiptPdf): Response
    {
        Gate::authorize('view', $sale);

        $sale->loadMissing(['items', 'cashier']);
        $filename = preg_replace('/[^A-Za-z0-9-]/', '-', $sale->order_reference);

        return response($receiptPdf->render($sale, tenant()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="receipt-'.$filename.'.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

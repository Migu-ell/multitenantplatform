<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\Models\Sale;
use App\Models\Tenant;
use App\Services\Documents\PdfRenderer;

final class ReceiptPdf
{
    public function __construct(private readonly PdfRenderer $renderer) {}

    public function render(Sale $sale, Tenant $shop): string
    {
        return $this->renderer->render('app.sales.receipt-pdf', [
            'sale' => $sale,
            'shop' => $shop,
        ]);
    }
}

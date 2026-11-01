<?php

declare(strict_types=1);

namespace App\Services\Quotations;

use App\Models\Quotation;
use App\Models\Tenant;
use App\Services\Documents\PdfRenderer;

final class QuotationPdf
{
    public function __construct(private readonly PdfRenderer $renderer) {}

    public function render(Quotation $quotation, Tenant $shop): string
    {
        return $this->renderer->render('app.quotations.pdf', [
            'quotation' => $quotation,
            'shop' => $shop,
        ]);
    }
}

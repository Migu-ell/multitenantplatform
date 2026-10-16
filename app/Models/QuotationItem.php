<?php

namespace App\Models;

use App\Models\Concerns\ImmutableLedger;

class QuotationItem extends TenantModel
{
    use ImmutableLedger;

    protected $fillable = ['quotation_id', 'product_id', 'name', 'uom', 'unit_price', 'quantity', 'line_total', 'identity_version', 'tracks_stock'];

    protected function casts(): array
    {
        return ['tracks_stock' => 'boolean', 'quantity' => 'integer'];
    }
}

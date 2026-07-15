<?php

namespace App\Models;

use App\Models\Concerns\ImmutableLedger;

class SaleItem extends TenantModel
{
    use ImmutableLedger;

    protected $fillable = [
        'sale_id', 'product_id', 'name',
        'uom', 'quantity', 'unit_price', 'line_total',
    ];

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}

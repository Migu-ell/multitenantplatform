<?php

namespace App\Models;

class PackageItem extends TenantModel
{
    protected $fillable = [
        'package_id', 'product_id',
        'quantity', 'unit_price', 'line_total',
    ];

    public function package()
    {
        return $this->belongsTo(Package::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}

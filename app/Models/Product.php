<?php

namespace App\Models;

class Product extends TenantModel
{
    protected $fillable = [
        'category_id', 'sku', 'name',
        'price', 'cost', 'stock', 'low_stock_threshold',
        'uom', 'alt_uom', 'alt_factor', 'alt_price', 'is_active',
    ];

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function stockLogs()
    {
        return $this->hasMany(StockLog::class);
    }

    public function isLowStock(): bool
    {
        return $this->stock <= $this->low_stock_threshold;
    }
}

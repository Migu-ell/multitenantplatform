<?php

namespace App\Models;

use App\Models\Concerns\InvalidatesForecasts;

class Product extends TenantModel
{
    use InvalidatesForecasts;

    protected $fillable = [
        'category_id', 'sku', 'name',
        'price', 'cost', 'stock', 'low_stock_threshold', 'tracks_stock',
        'uom', 'alt_uom', 'alt_factor', 'alt_price', 'is_active', 'warranty_days',
    ];

    protected $attributes = ['tracks_stock' => true, 'warranty_days' => 0];

    protected function casts(): array
    {
        return ['tracks_stock' => 'boolean', 'warranty_days' => 'integer'];
    }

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
        return $this->tracks_stock && $this->stock <= $this->low_stock_threshold;
    }
}

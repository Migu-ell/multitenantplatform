<?php

namespace App\Models;

use App\Models\Concerns\InvalidatesForecasts;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends TenantModel
{
    use InvalidatesForecasts;

    private ?string $originDatabase = null;

    protected static function booted(): void
    {
        $remember = static function (Product $product): void {
            $product->originDatabase = $product->getConnection()->getDatabaseName();
        };
        static::retrieved($remember);
        static::created($remember);
    }

    public function belongsToCurrentTenant(): bool
    {
        return tenancy()->initialized && $this->originDatabase !== null
            && $this->originDatabase === $this->getConnection()->getDatabaseName();
    }

    protected $fillable = [
        'category_id', 'sku', 'name',
        'price', 'cost', 'stock', 'low_stock_threshold', 'tracks_stock', 'tracks_expiry',
        'uom', 'alt_uom', 'alt_factor', 'alt_price', 'is_active', 'warranty_days',
    ];

    protected $attributes = ['tracks_stock' => true, 'tracks_expiry' => false, 'warranty_days' => 0, 'is_draft' => false];

    protected function casts(): array
    {
        return ['tracks_stock' => 'boolean', 'tracks_expiry' => 'boolean', 'warranty_days' => 'integer', 'is_draft' => 'boolean'];
    }

    public function draftReviewToken(): string
    {
        $fields = ['id', 'name', 'sku', 'category_id', 'uom', 'stock', 'tracks_stock', 'tracks_expiry',
            'low_stock_threshold', 'price', 'cost', 'alt_uom', 'alt_factor', 'alt_price',
            'is_draft', 'is_active', 'updated_at'];

        return hash('sha256', json_encode(array_map(fn (string $field) => $this->getRawOriginal($field), $fields), JSON_THROW_ON_ERROR));
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function stockLogs()
    {
        return $this->hasMany(StockLog::class);
    }

    public function stockDeliveries(): HasMany
    {
        return $this->hasMany(StockDelivery::class);
    }

    public function isLowStock(): bool
    {
        return ! $this->is_draft && $this->tracks_stock && $this->stock <= $this->low_stock_threshold;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockDelivery extends TenantModel
{
    protected $fillable = ['product_id', 'parent_delivery_id', 'verified_by', 'received_on', 'expires_on', 'lot_code', 'initial_quantity', 'remaining_quantity', 'source', 'clearance_review'];

    protected $attributes = ['clearance_review' => false];

    protected function casts(): array
    {
        return ['received_on' => 'date', 'expires_on' => 'date', 'initial_quantity' => 'integer', 'remaining_quantity' => 'integer', 'clearance_review' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockDeliveryMovement::class);
    }

    public function verifiedDeliveries(): HasMany
    {
        return $this->hasMany(self::class, 'parent_delivery_id');
    }
}

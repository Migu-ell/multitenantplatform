<?php

namespace App\Models;

use App\Models\Concerns\ImmutableLedger;
use App\Models\Concerns\InvalidatesForecasts;
use Carbon\CarbonImmutable;

class SaleItem extends TenantModel
{
    use ImmutableLedger, InvalidatesForecasts;

    protected $fillable = [
        'sale_id', 'product_id', 'name',
        'uom', 'quantity', 'unit_price', 'line_total', 'warranty_days',
    ];

    protected function casts(): array
    {
        return ['warranty_days' => 'integer'];
    }

    public function claims()
    {
        return $this->hasMany(RmaClaim::class);
    }

    public function warrantyEndsAt(): ?CarbonImmutable
    {
        return $this->warranty_days > 0 ? $this->sale->saleTime()?->addDays($this->warranty_days) : null;
    }

    public function warrantyStatus(): string
    {
        if ($this->warranty_days === null) {
            return 'Warranty not recorded';
        }
        if ($this->warranty_days === 0) {
            return 'No warranty';
        }

        return $this->warrantyEndsAt()?->isFuture() ? 'Under warranty' : 'Warranty expired';
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}

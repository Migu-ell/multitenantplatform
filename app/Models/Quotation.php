<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Quotation extends TenantModel
{
    protected $fillable = ['customer_id', 'customer_name', 'created_by', 'quote_no', 'subtotal', 'discount_amount', 'discount_type', 'labor_amount', 'vat_amount', 'tax_basis_points', 'total_amount', 'status', 'converted_sale_id', 'notes', 'terms', 'valid_until'];

    private ?string $originDatabase = null;

    public function belongsToCurrentTenant(): bool
    {
        return tenancy()->initialized && $this->originDatabase !== null
            && $this->originDatabase === $this->getConnection()->getDatabaseName();
    }

    protected function casts(): array
    {
        return ['valid_until' => 'date', 'tax_basis_points' => 'integer'];
    }

    protected static function booted(): void
    {
        $rememberOrigin = static function (Quotation $quote): void {
            $quote->originDatabase = $quote->getConnection()->getDatabaseName();
        };
        static::retrieved($rememberOrigin);
        static::created($rememberOrigin);
        static::updating(function (Quotation $quote): void {
            if (array_diff(array_keys($quote->getDirty()), ['status', 'converted_sale_id', 'updated_at']) !== [] || $quote->getOriginal('status') === 'converted') {
                throw new LogicException('Quotation snapshots cannot be edited.');
            }
        });
        static::deleting(fn () => throw new LogicException('Quotation snapshots cannot be deleted.'));
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuotationItem::class);
    }

    public function convertedSale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'converted_sale_id');
    }
}

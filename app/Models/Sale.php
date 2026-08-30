<?php

namespace App\Models;

use App\Models\Concerns\ImmutableLedger;

class Sale extends TenantModel
{
    use ImmutableLedger;

    protected $fillable = [
        'cashier_id', 'customer_id', 'quotation_id',
        'subtotal', 'discount_amount', 'vat_amount', 'total_amount',
        'amount_paid', 'change_amount', 'payment_method',
        'client_operation_id', 'client_payload_hash',
    ];

    protected $hidden = [
        'client_payload_hash',
    ];

    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function items()
    {
        return $this->hasMany(SaleItem::class);
    }

    public function quotation()
    {
        return $this->belongsTo(Quotation::class);
    }
}

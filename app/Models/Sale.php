<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    protected $fillable = [
        'tenant_id', 'cashier_id', 'customer_id', 'quotation_id',
        'subtotal', 'discount_amount', 'vat_amount', 'total_amount',
        'amount_paid', 'change_amount', 'payment_method',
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
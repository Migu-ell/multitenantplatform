<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockLog extends Model
{
    protected $fillable = [
        'tenant_id', 'product_id', 'action_by',
        'old_stock', 'new_stock', 'qty_changed',
        'action_type', 'note',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function actionBy()
    {
        return $this->belongsTo(User::class, 'action_by');
    }
}
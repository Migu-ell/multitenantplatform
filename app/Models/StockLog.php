<?php

namespace App\Models;

use App\Models\Concerns\ImmutableLedger;

class StockLog extends TenantModel
{
    use ImmutableLedger;

    protected $fillable = [
        'product_id', 'action_by',
        'inventory_import_batch_id',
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

    public function inventoryImportBatch()
    {
        return $this->belongsTo(InventoryImportBatch::class);
    }
}

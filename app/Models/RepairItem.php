<?php

namespace App\Models;

class RepairItem extends TenantModel
{
    protected $fillable = [
        'repair_job_id', 'product_id', 'custom_item_name',
        'quantity', 'unit_price', 'line_total',
    ];

    public function repairJob()
    {
        return $this->belongsTo(RepairJob::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}

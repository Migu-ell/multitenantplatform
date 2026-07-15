<?php

namespace App\Models;

class RepairJob extends TenantModel
{
    protected $fillable = [
        'technician_id', 'customer_id',
        'device', 'issue_description', 'status',
        'estimated_cost', 'final_cost',
        'technician_notes', 'completed_at',
    ];

    protected $casts = [
        'completed_at' => 'datetime',
    ];

    public function technician()
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function items()
    {
        return $this->hasMany(RepairItem::class);
    }
}

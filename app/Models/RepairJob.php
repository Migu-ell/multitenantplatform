<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RepairJob extends Model
{
    protected $fillable = [
        'tenant_id', 'technician_id', 'customer_id',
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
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

    public function allowsStatus(string $status, User $user): bool
    {
        if ($this->status === 'completed') {
            return false;
        }

        if ($status === $this->status) {
            return true;
        }

        $next = ['pending' => 'in_progress', 'in_progress' => 'released', 'released' => 'completed'];

        return ($next[$this->status] ?? null) === $status
            && ($status !== 'completed' || $user->role === 'shop_admin');
    }

    public function technician()
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}

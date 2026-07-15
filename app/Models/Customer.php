<?php

namespace App\Models;

class Customer extends TenantModel
{
    protected $fillable = [
        'name', 'contact_number', 'email',
    ];

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function repairJobs()
    {
        return $this->hasMany(RepairJob::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    protected $fillable = [
        'tenant_id', 'name', 'contact_number', 'email',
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
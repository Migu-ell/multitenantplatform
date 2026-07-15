<?php

namespace App\Models;

class Package extends TenantModel
{
    protected $fillable = [
        'code', 'name',
        'price', 'notes', 'is_active',
    ];

    public function items()
    {
        return $this->hasMany(PackageItem::class);
    }
}

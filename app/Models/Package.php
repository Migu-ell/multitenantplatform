<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Package extends Model
{
    protected $fillable = [
        'tenant_id', 'code', 'name',
        'price', 'notes', 'is_active',
    ];

    public function items()
    {
        return $this->hasMany(PackageItem::class);
    }
}
<?php

namespace App\Models;

class Category extends TenantModel
{
    protected $fillable = ['name'];

    public function products()
    {
        return $this->hasMany(Product::class);
    }
}

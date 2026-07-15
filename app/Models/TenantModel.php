<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

abstract class TenantModel extends Model
{
    /**
     * Tenant business data must fail closed when tenancy is not initialized.
     */
    protected $connection = 'tenant';
}

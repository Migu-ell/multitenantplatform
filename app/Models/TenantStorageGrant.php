<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Signed changes to a tenant's extra database allowance, in decimal GB. */
class TenantStorageGrant extends Model
{
    public const UPDATED_AT = null;

    protected $connection = 'central';

    protected $fillable = ['request_id', 'granted_by', 'delta_gigabytes'];
}

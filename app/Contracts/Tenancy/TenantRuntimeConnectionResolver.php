<?php

namespace App\Contracts\Tenancy;

use App\Models\Tenant;
use App\ValueObjects\TenantRuntimeCredentials;

interface TenantRuntimeConnectionResolver
{
    public function resolve(Tenant $tenant): TenantRuntimeCredentials;
}

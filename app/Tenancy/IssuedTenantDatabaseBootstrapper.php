<?php

declare(strict_types=1);

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper;
use Stancl\Tenancy\Contracts\Tenant;

final class IssuedTenantDatabaseBootstrapper extends DatabaseTenancyBootstrapper
{
    public function bootstrap(Tenant $tenant): void
    {
        $this->database->connectToTenant($tenant);

        if (app()->environment('local')) {
            DB::connection('tenant')->select('SELECT 1');
        }
    }
}

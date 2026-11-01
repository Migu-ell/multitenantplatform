<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Models\Tenant;
use App\Support\Tenancy\MySqlConnectionTarget;
use App\Support\Tenancy\MySqlTenantIdentifier;
use DomainException;
use Illuminate\Support\Facades\DB;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper;
use Stancl\Tenancy\Contracts\Tenant as TenantContract;
use Throwable;

final class RuntimeDatabaseTenancyBootstrapper extends DatabaseTenancyBootstrapper
{
    public function bootstrap(TenantContract $tenant)
    {
        if (! $tenant instanceof Tenant) {
            throw new DomainException('A canonical tenant is required.');
        }

        try {
            // The transport-only template has no shared credentials. Connect
            // through the readiness-checked resolver before probing the database.
            $this->database->connectToTenant($tenant);
            if (! MySqlConnectionTarget::matches(
                DB::connection('tenant'),
                'tenant',
                MySqlTenantIdentifier::databaseNameFor($tenant),
            )) {
                throw new DomainException('Tenant runtime database is not canonical.');
            }
        } catch (Throwable $exception) {
            $this->database->reconnectToCentral();

            throw $exception;
        }
    }
}

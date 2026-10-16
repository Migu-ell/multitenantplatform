<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use Illuminate\Support\Facades\DB;
use LogicException;

final class DestructiveTenantTestGuard
{
    public static function assertSafe(): void
    {
        if (config('tenancy.destructive_tests_allowed') !== true) {
            throw new LogicException('Destructive tenant test operations require explicit environment opt-in.');
        }

        if (! app()->environment('testing') || config('tenancy.database.prefix') !== 'testing_') {
            throw new LogicException('Destructive tenant test operations require the testing environment and testing_ prefix.');
        }

        if (config('database.default') !== 'central') {
            throw new LogicException('Destructive tenant test operations require the central default connection.');
        }

        foreach (['TEST_TOKEN', 'PARATEST', 'LARAVEL_PARALLEL_TESTING'] as $parallelVariable) {
            $value = getenv($parallelVariable);
            if ($value !== false && $value !== '') {
                throw new LogicException('Destructive tenancy tests cannot run in parallel.');
            }
        }

        foreach ([
            'central',
            'legacy_copy_source',
            'tenant_lifecycle_lock',
            'tenant_provisioner',
            'tenant_session_reaper',
            'tenant_migration',
            'tenant_template',
        ] as $connection) {
            if (config("database.connections.{$connection}.driver") !== 'mysql'
                || config("database.connections.{$connection}.host") !== 'mysql'
                || (int) config("database.connections.{$connection}.port") !== 3306
            ) {
                throw new LogicException("Destructive tenant tests require the isolated Sail MySQL service for [{$connection}].");
            }
        }

        if (! blank(config('database.connections.central.url'))) {
            throw new LogicException('Destructive tenant test operations require an empty central database URL.');
        }

        if (DB::connection('central')->getDatabaseName() !== 'testing') {
            throw new LogicException('Destructive tenant test operations require the central testing database.');
        }

        if (config('database.connections.legacy_copy_source.database') !== 'testing') {
            throw new LogicException('Destructive tenant tests require the legacy source testing database.');
        }
    }
}

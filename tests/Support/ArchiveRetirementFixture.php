<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Facades\DB;

final class ArchiveRetirementFixture
{
    public const MIGRATION = '2026_10_29_041226_retire_preserved_historical_archive_tables';

    public static function migration(): object
    {
        return require database_path('migrations/tenant/'.self::MIGRATION.'.php');
    }

    public static function withConnection(Tenant $tenant, callable $callback): mixed
    {
        $name = 'tenant_migration';
        $original = config("database.connections.{$name}");
        $previousDefault = DB::getDefaultConnection();
        $connection = $original;
        unset($connection['url']);
        $connection['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);

        try {
            DB::purge($name);
            config()->set("database.connections.{$name}", $connection);
            DB::setDefaultConnection($name);

            return $callback();
        } finally {
            DB::setDefaultConnection($previousDefault);
            DB::purge($name);
            config()->set("database.connections.{$name}", $original);
        }
    }

    public static function restore(Tenant $tenant): void
    {
        self::withConnection($tenant, function (): void {
            self::migration()->down();
        });
    }
}

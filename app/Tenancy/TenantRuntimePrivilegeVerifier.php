<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Enums\ProvisioningErrorCode;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Models\TenantDatabaseCredential;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class TenantRuntimePrivilegeVerifier
{
    /** @return array<string, bool|string> */
    public function verify(Tenant $tenant, TenantDatabaseCredential $credential, ?Tenant $otherTenant = null): array
    {
        $connectionName = 'tenant_runtime_privilege_probe';
        $original = config("database.connections.{$connectionName}");
        $database = MySqlTenantIdentifier::databaseNameFor($tenant);
        $ddlProbe = 'tenant_runtime_ddl_probe_'.Str::lower(Str::random(12));
        try {
            $connection = $this->runtimeConnectionConfig($database, $credential);
            DB::purge($connectionName);
            config()->set("database.connections.{$connectionName}", $connection);
            $probe = DB::connection($connectionName);
            $probe->disableQueryLog();

            return $this->verifyConnection(
                $tenant,
                $credential,
                $probe,
                $otherTenant,
                $ddlProbe,
            );
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
        } finally {
            DB::purge($connectionName);
            config()->set("database.connections.{$connectionName}", $original);
        }
    }

    /** @return array<string, bool|string> */
    public function verifyExisting(
        Tenant $tenant,
        TenantDatabaseCredential $credential,
        Connection $connection,
        ?Tenant $otherTenant = null,
    ): array {
        $database = MySqlTenantIdentifier::databaseNameFor($tenant);
        $ddlProbe = 'tenant_runtime_ddl_probe_'.Str::lower(Str::random(12));
        try {
            return $this->verifyConnection(
                $tenant,
                $credential,
                $connection,
                $otherTenant,
                $ddlProbe,
            );
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
        }
    }

    /** @return array<string, bool|string> */
    private function verifyConnection(
        Tenant $tenant,
        TenantDatabaseCredential $credential,
        Connection $probe,
        ?Tenant $otherTenant,
        string $ddlProbe,
    ): array {
        $database = MySqlTenantIdentifier::databaseNameFor($tenant);
        $identity = $probe->selectOne(
            'SELECT DATABASE() AS database_name, SUBSTRING_INDEX(CURRENT_USER(), ?, 1) AS username',
            ['@'],
        );
        if (! hash_equals($database, (string) ($identity->database_name ?? ''))
            || ! hash_equals(
                (string) $credential->runtime_username,
                (string) ($identity->username ?? ''),
            )
        ) {
            throw new RuntimeException('Runtime account reached an unexpected database or identity.');
        }

        $this->verifyDml($probe);
        $this->assertExactDmlGrant($probe, $database);

        $ddlUnexpectedlyCreated = false;
        $quotedDdlProbe = MySqlTenantIdentifier::quoteIdentifier($ddlProbe);
        try {
            $probe->unprepared("CREATE TABLE {$quotedDdlProbe} (`id` BIGINT PRIMARY KEY)");
            $ddlUnexpectedlyCreated = true;
        } catch (QueryException $exception) {
            $this->assertAuthorizationFailure($exception);
        }

        if ($ddlUnexpectedlyCreated) {
            $this->dropUnexpectedDdlProbe($database, $ddlProbe);

            throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
        }

        $this->assertAuthorizationDenied(
            $probe,
            'SELECT 1 FROM '.$this->quoteTrustedIdentifier((string) config('database.connections.central.database')).'.`tenants` LIMIT 1',
        );

        if ($otherTenant !== null) {
            $this->assertAuthorizationDenied(
                $probe,
                'SELECT 1 FROM '.MySqlTenantIdentifier::quoteIdentifier(MySqlTenantIdentifier::databaseNameFor($otherTenant)).'.`users` LIMIT 1',
            );
        }

        return [
            'selected_database' => $database,
            'runtime_username' => (string) $credential->runtime_username,
            'dml_allowed' => true,
            'ddl_denied' => true,
            'central_denied' => true,
            'other_tenant_denied' => $otherTenant !== null,
            'exact_dml_grant' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function runtimeConnectionConfig(string $database, TenantDatabaseCredential $credential): array
    {
        $template = config('database.connections.tenant_template');
        if (! is_array($template)) {
            throw new RuntimeException('Tenant runtime connection template is invalid.');
        }

        unset($template['url']);
        $template['database'] = $database;
        $template['username'] = (string) $credential->runtime_username;
        $template['password'] = (string) $credential->runtime_password;

        return $template;
    }

    private function verifyDml(Connection $probe): void
    {
        $probeId = (string) Str::uuid();
        $probe->transaction(function () use ($probe, $probeId): void {
            $probe->table('tenant_runtime_privilege_probes')->insert([
                'id' => $probeId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $probe->table('tenant_runtime_privilege_probes')->where('id', $probeId)->update(['updated_at' => now()]);
            if ($probe->table('tenant_runtime_privilege_probes')->where('id', $probeId)->first() === null) {
                throw new RuntimeException('Tenant runtime DML probe could not be read.');
            }
            $probe->table('tenant_runtime_privilege_probes')->where('id', $probeId)->delete();
        });
    }

    private function assertExactDmlGrant(Connection $connection, string $database): void
    {
        $expectedScope = MySqlTenantIdentifier::quoteDatabaseGrantIdentifier($database).'.*';
        $expectedPrivileges = ['DELETE', 'INSERT', 'SELECT', 'UPDATE'];
        $foundExpectedGrant = false;

        foreach ($connection->select('SHOW GRANTS FOR CURRENT_USER') as $grantRow) {
            $grant = (string) array_values((array) $grantRow)[0];
            if (str_starts_with($grant, 'GRANT USAGE ON *.* TO ')) {
                continue;
            }

            if (preg_match('/\AGRANT (.+) ON (.+) TO /D', $grant, $matches) !== 1
                || $matches[2] !== $expectedScope
            ) {
                throw new RuntimeException('Tenant runtime account has an unexpected grant scope.');
            }

            $privileges = array_map('trim', explode(',', $matches[1]));
            sort($privileges);
            if ($privileges !== $expectedPrivileges || $foundExpectedGrant) {
                throw new RuntimeException('Tenant runtime account has unexpected privileges.');
            }

            $foundExpectedGrant = true;
        }

        if (! $foundExpectedGrant) {
            throw new RuntimeException('Tenant runtime account DML grant is missing.');
        }
    }

    private function assertAuthorizationDenied(Connection $connection, string $sql): void
    {
        try {
            $connection->select($sql);
        } catch (QueryException $exception) {
            $this->assertAuthorizationFailure($exception);

            return;
        }

        throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
    }

    private function assertAuthorizationFailure(QueryException $exception): void
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        if ($sqlState !== '42000' || ! in_array($driverCode, [1044, 1142, 1143], true)) {
            throw $exception;
        }
    }

    private function dropUnexpectedDdlProbe(string $database, string $table): void
    {
        $connection = DB::connection('tenant_provisioner');
        $connection->disableQueryLog();
        $connection->unprepared(
            'DROP TABLE IF EXISTS '.MySqlTenantIdentifier::quoteIdentifier($database).'.'.MySqlTenantIdentifier::quoteIdentifier($table),
        );
    }

    private function quoteTrustedIdentifier(string $identifier): string
    {
        if (preg_match('/\A[a-zA-Z0-9_]+\z/D', $identifier) !== 1) {
            throw new RuntimeException('Central database identifier is invalid.');
        }

        return '`'.$identifier.'`';
    }
}

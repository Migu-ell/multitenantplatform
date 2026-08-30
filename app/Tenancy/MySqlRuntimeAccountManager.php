<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Enums\ProvisioningWorkflow;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Models\TenantDatabaseCredential;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\DestructiveTenantTestGuard;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class MySqlRuntimeAccountManager
{
    public function assertRotationCapability(): void
    {
        try {
            $connection = DB::connection('tenant_session_reaper');
            $connection->disableQueryLog();
            $privileges = [];

            foreach ($connection->select('SHOW GRANTS FOR CURRENT_USER') as $grantRow) {
                $grant = (string) array_values((array) $grantRow)[0];
                if (preg_match('/\AGRANT (.+) ON \*\.\* TO /D', $grant, $matches) !== 1) {
                    continue;
                }

                foreach (array_map('trim', explode(',', $matches[1])) as $privilege) {
                    $privileges[strtoupper($privilege)] = true;
                }
            }

            if (isset($privileges['ALL PRIVILEGES'])) {
                return;
            }

            if (! isset($privileges['PROCESS'], $privileges['CONNECTION_ADMIN'])) {
                throw new \RuntimeException('Tenant session reaper privileges are missing.');
            }
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(
                ProvisioningErrorCode::RuntimeGrantFailed,
                $exception,
            );
        }
    }

    public function revokeForRotation(
        Tenant $tenant,
        TenantDatabaseCredential $credential,
        TenantProvisioningAttempt $attempt,
    ): void {
        try {
            $validatedCredential = DB::connection('central')->transaction(function () use (
                $tenant,
                $credential,
                $attempt,
            ): TenantDatabaseCredential {
                $lockedTenant = Tenant::query()
                    ->whereKey($tenant->getTenantKey())
                    ->lockForUpdate()
                    ->first();
                $lockedAttempt = TenantProvisioningAttempt::query()
                    ->whereKey($attempt->getKey())
                    ->lockForUpdate()
                    ->first();
                $lockedCredential = TenantDatabaseCredential::query()
                    ->whereKey($credential->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($lockedTenant === null
                    || $lockedAttempt === null
                    || $lockedCredential === null
                    || (string) $lockedTenant->current_provisioning_attempt_id !== (string) $lockedAttempt->getKey()
                    || (string) $lockedAttempt->tenant_id !== (string) $lockedTenant->getTenantKey()
                    || (string) $lockedCredential->tenant_id !== (string) $lockedTenant->getTenantKey()
                    || $lockedAttempt->state !== ProvisioningAttemptState::Running
                    || $lockedAttempt->stage !== ProvisioningStage::Migrated
                    || ((string) $lockedCredential->issued_for_attempt_id === (string) $lockedAttempt->getKey()
                        && (int) $lockedCredential->issued_for_run_generation >= (int) $lockedAttempt->run_generation)
                ) {
                    throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
                }

                return $lockedCredential;
            });

            $this->applyRevokeForRotation($tenant, $validatedCredential);
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('Tenant runtime account revocation failed.', [
                'tenant_id' => (string) $tenant->getTenantKey(),
                'database' => MySqlTenantIdentifier::databaseNameFor($tenant),
                'generation' => (int) $credential->credential_generation,
                'exception_type' => $exception::class,
            ]);

            throw new TenantProvisioningException(ProvisioningErrorCode::RuntimeGrantFailed);
        }
    }

    public function grant(Tenant $tenant, TenantDatabaseCredential $credential): void
    {
        try {
            $validatedCredential = DB::connection('central')->transaction(function () use ($tenant, $credential): TenantDatabaseCredential {
                $lockedTenant = Tenant::query()->whereKey($tenant->getTenantKey())->lockForUpdate()->first();
                $lockedAttempt = $lockedTenant === null
                    ? null
                    : TenantProvisioningAttempt::query()
                        ->whereKey($lockedTenant->current_provisioning_attempt_id)
                        ->lockForUpdate()
                        ->first();
                $lockedCredential = TenantDatabaseCredential::query()
                    ->whereKey($credential->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($lockedTenant === null
                    || $lockedCredential === null
                    || $lockedAttempt === null
                    || (string) $lockedCredential->tenant_id !== (string) $lockedTenant->getTenantKey()
                    || (string) $lockedCredential->issued_for_attempt_id !== (string) $lockedTenant->current_provisioning_attempt_id
                    || (int) $lockedCredential->issued_for_run_generation !== (int) $lockedAttempt->run_generation
                    || $lockedAttempt->state !== ProvisioningAttemptState::Running
                    || ! in_array($lockedAttempt->stage, [
                        ProvisioningStage::Migrated,
                        ProvisioningStage::RuntimeGranted,
                        ProvisioningStage::AdminCreated,
                        ProvisioningStage::DataCopied,
                        ProvisioningStage::Verified,
                    ], true)
                ) {
                    throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
                }

                return $lockedCredential;
            });

            $this->applyGrant($tenant, $validatedCredential);
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('Tenant runtime account grant failed.', [
                'tenant_id' => (string) $tenant->getTenantKey(),
                'database' => MySqlTenantIdentifier::databaseNameFor($tenant),
                'generation' => (int) $credential->credential_generation,
                'exception_type' => $exception::class,
            ]);

            throw new TenantProvisioningException(ProvisioningErrorCode::RuntimeGrantFailed);
        }
    }

    /**
     * Backup access is granted as each canonical schema appears. This keeps
     * the backup reader off unmarked/future wildcard schemas.
     */
    public function grantBackupReader(Tenant $tenant): void
    {
        try {
            $database = MySqlTenantIdentifier::databaseNameFor($tenant);
            $connection = DB::connection('tenant_provisioner');
            $connection->disableQueryLog();
            $host = (string) config('tenancy.runtime_account_host');
            TenantDatabaseCredential::assertRuntimeAccountHost($host);
            $account = $this->quoteValue($connection, 'backup_reader')
                .'@'.$this->quoteValue($connection, $host);
            $quotedDatabase = MySqlTenantIdentifier::quoteDatabaseGrantIdentifier($database);

            $this->executePrivilegedStatement(
                $connection,
                "GRANT SELECT, SHOW VIEW, TRIGGER, EVENT ON {$quotedDatabase}.* TO {$account}",
            );
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(
                ProvisioningErrorCode::RuntimeGrantFailed,
                $exception,
            );
        }
    }

    public function lockForLegacyCopy(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        TenantDatabaseCredential $credential,
        int $protectedSessionId,
    ): void {
        if ($protectedSessionId < 1) {
            throw new TenantProvisioningException(ProvisioningErrorCode::RuntimeGrantFailed);
        }

        $validatedCredential = $this->validatedLegacyCopyCredential(
            $tenant,
            $attempt,
            $credential,
            ProvisioningAttemptState::Running,
            [
                ProvisioningStage::RuntimeGranted,
                ProvisioningStage::DataCopied,
                ProvisioningStage::Verified,
            ],
        );

        try {
            $connection = DB::connection('tenant_provisioner');
            $connection->disableQueryLog();
            $account = $this->quoteAccount(
                $connection,
                (string) $validatedCredential->runtime_username,
                (string) $validatedCredential->runtime_account_host,
            );

            $this->executePrivilegedStatement($connection, "ALTER USER {$account} ACCOUNT LOCK");
            $this->terminateAccountSessions(
                (string) $validatedCredential->runtime_username,
                [$protectedSessionId],
            );

            $remaining = $this->accountSessionIds(
                $connection,
                (string) $validatedCredential->runtime_username,
            );
            if (array_values($remaining) !== [$protectedSessionId]) {
                throw new \RuntimeException('Legacy copy account session boundary is invalid.');
            }
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(
                ProvisioningErrorCode::RuntimeGrantFailed,
                $exception,
            );
        }
    }

    public function unlockAfterLegacyCopy(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        TenantDatabaseCredential $credential,
    ): void {
        $validatedCredential = $this->validatedLegacyCopyCredential(
            $tenant,
            $attempt,
            $credential,
            ProvisioningAttemptState::Succeeded,
            [ProvisioningStage::Verified],
        );

        try {
            $connection = DB::connection('tenant_provisioner');
            $connection->disableQueryLog();
            $account = $this->quoteAccount(
                $connection,
                (string) $validatedCredential->runtime_username,
                (string) $validatedCredential->runtime_account_host,
            );
            $this->executePrivilegedStatement($connection, "ALTER USER {$account} ACCOUNT UNLOCK");
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(
                ProvisioningErrorCode::RuntimeGrantFailed,
                $exception,
            );
        }
    }

    public function lockCompletedLegacyCopy(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        TenantDatabaseCredential $credential,
    ): void {
        $validatedCredential = $this->validatedLegacyCopyCredential(
            $tenant,
            $attempt,
            $credential,
            ProvisioningAttemptState::Succeeded,
            [ProvisioningStage::Verified],
        );

        try {
            $connection = DB::connection('tenant_provisioner');
            $connection->disableQueryLog();
            $account = $this->quoteAccount(
                $connection,
                (string) $validatedCredential->runtime_username,
                (string) $validatedCredential->runtime_account_host,
            );
            $this->executePrivilegedStatement($connection, "ALTER USER {$account} ACCOUNT LOCK");
            $this->terminateAccountSessions(
                (string) $validatedCredential->runtime_username,
            );
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(
                ProvisioningErrorCode::RuntimeGrantFailed,
                $exception,
            );
        }
    }

    /** Test cleanup only. Production account deletion is deliberately unavailable. */
    public function dropForTesting(TenantDatabaseCredential $credential): void
    {
        DestructiveTenantTestGuard::assertSafe();

        $connection = DB::connection('tenant_provisioner');
        $connection->disableQueryLog();
        $account = $this->quoteAccount($connection, (string) $credential->runtime_username, (string) $credential->runtime_account_host);
        $connection->unprepared("DROP USER IF EXISTS {$account}");
    }

    private function applyGrant(Tenant $tenant, TenantDatabaseCredential $credential): void
    {
        $database = MySqlTenantIdentifier::databaseNameFor($tenant);
        if (! hash_equals($database, (string) $credential->canonical_database_name)) {
            throw new TenantProvisioningException(ProvisioningErrorCode::RuntimeGrantFailed);
        }

        MySqlTenantIdentifier::assertRuntimeUsername((string) $credential->runtime_username);
        TenantDatabaseCredential::assertRuntimeAccountHost((string) $credential->runtime_account_host);
        if ((string) $credential->runtime_password === '') {
            throw new TenantProvisioningException(ProvisioningErrorCode::RuntimeGrantFailed);
        }

        $connection = DB::connection('tenant_provisioner');
        $connection->disableQueryLog();
        $account = $this->quoteAccount($connection, (string) $credential->runtime_username, (string) $credential->runtime_account_host);
        $password = $this->quoteValue($connection, (string) $credential->runtime_password);
        $quotedDatabase = MySqlTenantIdentifier::quoteDatabaseGrantIdentifier($database);
        $transportSecurity = config('tenancy.runtime_account_require_ssl') === true ? ' REQUIRE SSL' : '';

        $this->executePrivilegedStatement(
            $connection,
            "CREATE USER IF NOT EXISTS {$account} IDENTIFIED BY {$password}{$transportSecurity}",
        );
        $this->executePrivilegedStatement(
            $connection,
            "ALTER USER {$account} IDENTIFIED BY {$password}{$transportSecurity} ACCOUNT UNLOCK",
        );
        $this->executePrivilegedStatement(
            $connection,
            "REVOKE ALL PRIVILEGES, GRANT OPTION FROM {$account}",
        );
        $this->executePrivilegedStatement(
            $connection,
            "GRANT SELECT, INSERT, UPDATE, DELETE ON {$quotedDatabase}.* TO {$account}",
        );
    }

    private function applyRevokeForRotation(
        Tenant $tenant,
        TenantDatabaseCredential $credential,
    ): void {
        $this->assertRotationCapability();

        $database = MySqlTenantIdentifier::databaseNameFor($tenant);
        if (! hash_equals($database, (string) $credential->canonical_database_name)) {
            throw new TenantProvisioningException(ProvisioningErrorCode::RuntimeGrantFailed);
        }

        MySqlTenantIdentifier::assertRuntimeUsername((string) $credential->runtime_username);
        TenantDatabaseCredential::assertRuntimeAccountHost((string) $credential->runtime_account_host);
        if ((string) $credential->runtime_password === '') {
            throw new TenantProvisioningException(ProvisioningErrorCode::RuntimeGrantFailed);
        }

        $connection = DB::connection('tenant_provisioner');
        $connection->disableQueryLog();
        $account = $this->quoteAccount(
            $connection,
            (string) $credential->runtime_username,
            (string) $credential->runtime_account_host,
        );
        $password = $this->quoteValue($connection, (string) $credential->runtime_password);
        $transportSecurity = config('tenancy.runtime_account_require_ssl') === true ? ' REQUIRE SSL' : '';

        $this->executePrivilegedStatement(
            $connection,
            "CREATE USER IF NOT EXISTS {$account} IDENTIFIED BY {$password}{$transportSecurity} ACCOUNT LOCK",
        );
        $this->executePrivilegedStatement($connection, "ALTER USER {$account} ACCOUNT LOCK");
        $this->executePrivilegedStatement(
            $connection,
            "REVOKE ALL PRIVILEGES, GRANT OPTION FROM {$account}",
        );
        $this->assertUsageOnly($connection, $account);
        $this->terminateAccountSessions(
            (string) $credential->runtime_username,
        );
    }

    private function assertUsageOnly(Connection $connection, string $account): void
    {
        foreach ($connection->select("SHOW GRANTS FOR {$account}") as $grantRow) {
            $grant = (string) array_values((array) $grantRow)[0];

            if (! str_starts_with($grant, 'GRANT USAGE ON *.* TO ')) {
                throw new \RuntimeException('Tenant runtime account still has privileges.');
            }
        }
    }

    /** @param list<int> $protectedSessionIds */
    private function terminateAccountSessions(
        string $username,
        array $protectedSessionIds = [],
    ): void {
        MySqlTenantIdentifier::assertRuntimeUsername($username);
        $connection = DB::connection('tenant_session_reaper');
        $connection->disableQueryLog();

        foreach ($this->accountSessionIds($connection, $username) as $sessionId) {
            if (in_array($sessionId, $protectedSessionIds, true)) {
                continue;
            }

            try {
                $connection->unprepared("KILL CONNECTION {$sessionId}");
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1094) {
                    throw $exception;
                }
            }
        }

        $remaining = array_values(array_diff(
            $this->accountSessionIds($connection, $username),
            $protectedSessionIds,
        ));
        if ($remaining !== []) {
            throw new \RuntimeException('Tenant runtime account sessions remain active.');
        }
    }

    /**
     * @param  list<ProvisioningStage>  $allowedStages
     */
    private function validatedLegacyCopyCredential(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        TenantDatabaseCredential $credential,
        ProvisioningAttemptState $expectedState,
        array $allowedStages,
    ): TenantDatabaseCredential {
        return DB::connection('central')->transaction(function () use (
            $tenant,
            $attempt,
            $credential,
            $expectedState,
            $allowedStages,
        ): TenantDatabaseCredential {
            $lockedTenant = Tenant::query()
                ->whereKey($tenant->getTenantKey())
                ->lockForUpdate()
                ->first();
            $lockedAttempt = TenantProvisioningAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->first();
            $lockedCredential = TenantDatabaseCredential::query()
                ->whereKey($tenant->getTenantKey())
                ->lockForUpdate()
                ->first();

            if ($lockedTenant === null
                || $lockedAttempt === null
                || $lockedCredential === null
                || $lockedAttempt->workflow !== ProvisioningWorkflow::LegacyCopy
                || $lockedAttempt->state !== $expectedState
                || ! in_array($lockedAttempt->stage, $allowedStages, true)
                || ! hash_equals(
                    (string) $lockedTenant->current_provisioning_attempt_id,
                    (string) $lockedAttempt->getKey(),
                )
                || ! hash_equals(
                    (string) $lockedTenant->getTenantKey(),
                    (string) $lockedAttempt->tenant_id,
                )
                || ! hash_equals(
                    (string) $lockedAttempt->getKey(),
                    (string) $lockedCredential->issued_for_attempt_id,
                )
                || (int) $lockedCredential->issued_for_run_generation !== (int) $lockedAttempt->run_generation
                || (int) $credential->issued_for_run_generation !== (int) $lockedAttempt->run_generation
                || (int) $credential->credential_generation !== (int) $lockedCredential->credential_generation
            ) {
                throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
            }

            return $lockedCredential;
        });
    }

    /** @return list<int> */
    private function accountSessionIds(Connection $connection, string $username): array
    {
        return collect($connection->select(
            <<<'SQL'
                SELECT ID AS session_id
                FROM information_schema.PROCESSLIST
                WHERE USER = ?
                  AND ID <> CONNECTION_ID()
                SQL,
            [$username],
        ))
            ->map(static fn (object $row): int => (int) $row->session_id)
            ->filter(static fn (int $sessionId): bool => $sessionId > 0)
            ->values()
            ->all();
    }

    private function executePrivilegedStatement(Connection $connection, string $statement): void
    {
        if ($connection->getPdo()->exec($statement) === false) {
            throw new \RuntimeException('MySQL account statement failed.');
        }
    }

    private function quoteAccount(Connection $connection, string $username, string $host): string
    {
        MySqlTenantIdentifier::assertRuntimeUsername($username);
        TenantDatabaseCredential::assertRuntimeAccountHost($host);

        return $this->quoteValue($connection, $username).'@'.$this->quoteValue($connection, $host);
    }

    private function quoteValue(Connection $connection, string $value): string
    {
        $quoted = $connection->getPdo()->quote($value);
        if (! is_string($quoted)) {
            throw new \RuntimeException('MySQL value quoting failed.');
        }

        return $quoted;
    }
}

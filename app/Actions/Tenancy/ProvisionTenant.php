<?php

declare(strict_types=1);

namespace App\Actions\Tenancy;

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Enums\ProvisioningWorkflow;
use App\Enums\TenantDatabaseOwnerKind;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Models\TenantDatabaseCredential;
use App\Models\TenantProvisioningAttempt;
use App\Services\Tenancy\TenantSchemaDeploymentRecorder;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\MySqlRuntimeAccountManager;
use App\Tenancy\MySqlTenantProvisioningLock;
use App\Tenancy\SafeMySqlDatabaseManager;
use App\Tenancy\ScopedIssuedTenantConnection;
use App\Tenancy\TenantDatabaseOwnershipMarker;
use App\Tenancy\TenantMigrationRunner;
use App\Tenancy\TenantRuntimeCredentialIssuer;
use App\Tenancy\TenantRuntimePrivilegeVerifier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stancl\Tenancy\Exceptions\DomainOccupiedByOtherTenantException;
use Throwable;

final class ProvisionTenant
{
    public function __construct(
        private readonly SafeMySqlDatabaseManager $databaseManager,
        private readonly TenantDatabaseOwnershipMarker $ownershipMarker,
        private readonly TenantMigrationRunner $migrationRunner,
        private readonly TenantRuntimeCredentialIssuer $credentialIssuer,
        private readonly MySqlRuntimeAccountManager $runtimeAccountManager,
        private readonly TenantRuntimePrivilegeVerifier $privilegeVerifier,
        private readonly TenantSchemaDeploymentRecorder $schemaDeployments,
        private readonly MySqlTenantProvisioningLock $provisioningLock,
        private readonly ScopedIssuedTenantConnection $issuedConnection,
    ) {}

    public function provision(string $attemptId, int $runGeneration): void
    {
        try {
            if (TenantProvisioningAttempt::query()->whereKey($attemptId)->value('workflow')
                === ProvisioningWorkflow::LegacyCopy->value
            ) {
                throw new TenantProvisioningException(ProvisioningErrorCode::WorkflowMismatch);
            }

            $tenant = $this->claim($attemptId, $runGeneration);
            if ($tenant === null) {
                return;
            }

            $this->provisioningLock->run($tenant, function () use ($attemptId, $runGeneration): void {
                if ($this->currentAttempt($attemptId, $runGeneration) === null) {
                    return;
                }

                $this->createOrAssertDatabase($attemptId, $runGeneration);
                $this->migrate($attemptId, $runGeneration);
                $credential = $this->grantRuntimeAccess($attemptId, $runGeneration);
                $this->upsertAdministrator($attemptId, $runGeneration, $credential);
                $this->verify($attemptId, $runGeneration, $credential);
                $this->complete($attemptId, $runGeneration);
            });
        } catch (TenantProvisioningException $exception) {
            if ($exception->errorCode === ProvisioningErrorCode::AttemptConflict) {
                return;
            }

            $this->recordFailure($attemptId, $runGeneration, $exception->errorCode);
            $this->logFailure($attemptId, $runGeneration, $exception->errorCode, $exception);

            throw new TenantProvisioningException($exception->errorCode);
        } catch (Throwable $exception) {
            $errorCode = ProvisioningErrorCode::UnexpectedFailure;
            $this->recordFailure($attemptId, $runGeneration, $errorCode);
            $this->logFailure($attemptId, $runGeneration, $errorCode, $exception);

            throw new TenantProvisioningException($errorCode);
        } finally {
            $this->endTenancyBestEffort($attemptId, $runGeneration);
        }
    }

    public function recordFailure(
        string $attemptId,
        int $runGeneration,
        ProvisioningErrorCode $errorCode,
    ): void {
        try {
            $tenantId = TenantProvisioningAttempt::query()->whereKey($attemptId)->value('tenant_id');
            if (! is_string($tenantId)) {
                return;
            }

            DB::connection('central')->transaction(function () use ($tenantId, $attemptId, $runGeneration, $errorCode): void {
                $tenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->first();
                $attempt = TenantProvisioningAttempt::query()->whereKey($attemptId)->lockForUpdate()->first();

                if (! $this->matchesCurrentAttempt($tenant, $attempt, $attemptId, $runGeneration)
                    || $attempt->state === ProvisioningAttemptState::Succeeded
                ) {
                    return;
                }

                $failedAt = now();
                $attempt->forceFill([
                    'state' => ProvisioningAttemptState::Failed,
                    'error_code' => $errorCode,
                    'failed_at' => $failedAt,
                ])->save();

                $tenant->forceFill([
                    'status' => $tenant->status === 'inactive' && $tenant->requested_status === 'inactive'
                        ? 'inactive'
                        : 'failed',
                    'provisioning_error' => $errorCode->safeMessage(),
                    'provisioning_failed_at' => $failedAt,
                ])->save();
            });
        } catch (Throwable) {
            // Failure persistence is best effort. A central outage must never
            // replace the already-sanitized exception delivered to the worker.
        }
    }

    private function claim(string $attemptId, int $runGeneration): ?Tenant
    {
        $tenantId = TenantProvisioningAttempt::query()->whereKey($attemptId)->value('tenant_id');
        if (! is_string($tenantId)) {
            return null;
        }

        return DB::connection('central')->transaction(function () use ($tenantId, $attemptId, $runGeneration): ?Tenant {
            $tenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->first();
            $attempt = TenantProvisioningAttempt::query()->whereKey($attemptId)->lockForUpdate()->first();

            if (! $this->matchesCurrentAttempt($tenant, $attempt, $attemptId, $runGeneration)
                || $attempt->state === ProvisioningAttemptState::Succeeded
            ) {
                return null;
            }

            if ($attempt->state === ProvisioningAttemptState::Running
                && ! $this->executionLeaseExpired($attempt)
            ) {
                return null;
            }

            $attemptValues = [
                'state' => ProvisioningAttemptState::Running,
                'execution_count' => (int) $attempt->execution_count + 1,
                'error_code' => null,
                'failed_at' => null,
                'claimed_at' => now(),
            ];

            if ($attempt->stage === ProvisioningStage::Pending) {
                $attemptValues['stage'] = ProvisioningStage::Claimed;
            }

            $attempt->forceFill($attemptValues)->save();
            $tenant->forceFill([
                'status' => $tenant->status === 'inactive' && $tenant->requested_status === 'inactive'
                    ? 'inactive'
                    : 'provisioning',
                'provisioning_error' => null,
                'provisioning_failed_at' => null,
            ])->save();

            return $tenant->fresh();
        });
    }

    private function executionLeaseExpired(TenantProvisioningAttempt $attempt): bool
    {
        if ($attempt->claimed_at === null) {
            return false;
        }

        return $attempt->claimed_at->lte(
            now()->subSeconds((int) config('tenancy.provisioning_lease_seconds')),
        );
    }

    private function createOrAssertDatabase(string $attemptId, int $runGeneration): void
    {
        $attempt = $this->requireCurrentAttemptWithLock($attemptId, $runGeneration);
        $tenant = $attempt->tenant;
        $connection = DB::connection('tenant_provisioner');
        $connection->disableQueryLog();
        $this->databaseManager->setConnection('tenant_provisioner');
        $databaseName = MySqlTenantIdentifier::databaseNameFor($tenant);

        if ($this->stageRank($attempt->stage) >= $this->stageRank(ProvisioningStage::DatabaseCreated)) {
            $this->ownershipMarker->assertOwnedBy(
                $connection,
                $tenant,
                TenantDatabaseOwnerKind::Provisioning,
                $attemptId,
            );
            $this->runtimeAccountManager->grantBackupReader($tenant);
            $this->provisioningLock->assertOwned($tenant);

            return;
        }

        if ($this->databaseManager->databaseExists($databaseName)) {
            $this->ownershipMarker->assertOwnedBy(
                $connection,
                $tenant,
                TenantDatabaseOwnerKind::Provisioning,
                $attemptId,
            );
        } else {
            try {
                $this->databaseManager->createDatabase($tenant);
            } catch (Throwable $exception) {
                throw new TenantProvisioningException(ProvisioningErrorCode::DatabaseCreateFailed, $exception);
            }

            $this->ownershipMarker->create(
                $connection,
                $tenant,
                TenantDatabaseOwnerKind::Provisioning,
                $attemptId,
            );
        }

        $this->runtimeAccountManager->grantBackupReader($tenant);
        $this->provisioningLock->assertOwned($tenant);
        $this->checkpoint($attemptId, $runGeneration, ProvisioningStage::DatabaseCreated);
    }

    private function migrate(string $attemptId, int $runGeneration): void
    {
        $attempt = $this->requireCurrentAttemptWithLock($attemptId, $runGeneration);
        if ($this->stageRank($attempt->stage) >= $this->stageRank(ProvisioningStage::Migrated)) {
            return;
        }

        $this->migrationRunner->migrate($attempt->tenant);
        $this->provisioningLock->assertOwned($attempt->tenant);
        $this->checkpoint($attemptId, $runGeneration, ProvisioningStage::Migrated);
    }

    private function grantRuntimeAccess(string $attemptId, int $runGeneration): TenantDatabaseCredential
    {
        $attempt = $this->requireCurrentAttemptWithLock($attemptId, $runGeneration);
        $tenant = $attempt->tenant;
        $existing = $tenant->runtimeDatabaseCredential()->first();
        $rotate = $existing !== null
            && ((string) $existing->issued_for_attempt_id !== (string) $attempt->getKey()
                || (int) $existing->issued_for_run_generation !== $runGeneration);

        if ($rotate) {
            $this->runtimeAccountManager->revokeForRotation($tenant, $existing, $attempt);
        }

        $credential = $this->credentialIssuer->issueFor($tenant, $attempt, $rotate);

        if ($this->stageRank($attempt->stage) < $this->stageRank(ProvisioningStage::RuntimeGranted)) {
            $this->provisioningLock->assertOwned($tenant);
            $this->runtimeAccountManager->grant($tenant, $credential);
            $this->provisioningLock->assertOwned($tenant);
            $this->checkpoint(
                $attemptId,
                $runGeneration,
                ProvisioningStage::RuntimeGranted,
                $credential,
            );
        }

        return $credential->fresh();
    }

    private function upsertAdministrator(
        string $attemptId,
        int $runGeneration,
        TenantDatabaseCredential $credential,
    ): void {
        $attempt = $this->requireCurrentAttemptWithLock($attemptId, $runGeneration);
        if ($this->stageRank($attempt->stage) >= $this->stageRank(ProvisioningStage::AdminCreated)) {
            return;
        }

        try {
            $this->issuedConnection->runForRunning(
                $attempt->tenant,
                $attempt,
                $credential,
                function (string $connectionName) use ($attempt): void {
                    DB::connection($connectionName)->transaction(function () use (
                        $connectionName,
                        $attempt,
                    ): void {
                        $connection = DB::connection($connectionName);
                        $existing = $connection->table('users')
                            ->where('email', $attempt->tenant->email)
                            ->first(['id']);
                        $values = [
                            'name' => $attempt->tenant->owner_name,
                            'email' => $attempt->tenant->email,
                            'password' => (string) $attempt->admin_password_hash,
                            'role' => 'shop_admin',
                            'is_active' => 1,
                            'updated_at' => now(),
                        ];

                        if ($existing === null) {
                            $connection->table('users')->insert([
                                ...$values,
                                'created_at' => now(),
                            ]);

                            return;
                        }

                        $connection->table('users')
                            ->where('id', $existing->id)
                            ->update($values);
                    });
                },
            );
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(ProvisioningErrorCode::AdminUpsertFailed, $exception);
        }

        $this->provisioningLock->assertOwned($attempt->tenant);
        $this->checkpoint($attemptId, $runGeneration, ProvisioningStage::AdminCreated);
    }

    private function verify(
        string $attemptId,
        int $runGeneration,
        TenantDatabaseCredential $credential,
    ): void {
        $attempt = $this->requireCurrentAttemptWithLock($attemptId, $runGeneration);
        $alreadyVerified = $this->stageRank($attempt->stage) >= $this->stageRank(ProvisioningStage::Verified);

        try {
            $tenant = $attempt->tenant;
            $this->ownershipMarker->assertOwnedBy(
                DB::connection('tenant_provisioner'),
                $tenant,
                TenantDatabaseOwnerKind::Provisioning,
                $attemptId,
            );
            $this->migrationRunner->verify($tenant);
            $otherTenant = $this->verifiedOtherTenant($tenant);
            $this->privilegeVerifier->verify($tenant, $credential, $otherTenant);
            $this->issuedConnection->runForRunning(
                $tenant,
                $attempt,
                $credential,
                fn (string $connectionName) => $this->verifyAdministrator(
                    $attempt,
                    $connectionName,
                ),
            );
            $this->schemaDeployments->record($tenant, $attempt);
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed, $exception);
        }

        $this->provisioningLock->assertOwned($attempt->tenant);
        if (! $alreadyVerified) {
            $this->checkpoint(
                $attemptId,
                $runGeneration,
                ProvisioningStage::Verified,
                $credential,
            );
        }
    }

    private function verifyAdministrator(
        TenantProvisioningAttempt $attempt,
        string $connectionName,
    ): void {
        $administrator = DB::connection($connectionName)
            ->table('users')
            ->where('email', $attempt->tenant->email)
            ->first(['role', 'is_active', 'password']);

        if ($administrator === null
            || (string) $administrator->role !== 'shop_admin'
            || ! (bool) $administrator->is_active
            || ! hash_equals(
                (string) $attempt->admin_password_hash,
                (string) $administrator->password,
            )
        ) {
            throw new RuntimeException('Tenant administrator verification failed.');
        }
    }

    private function complete(string $attemptId, int $runGeneration): void
    {
        $currentAttempt = $this->requireCurrentAttemptWithLock($attemptId, $runGeneration);
        $tenantId = $currentAttempt->tenant_id;

        try {
            DB::connection('central')->transaction(function () use ($tenantId, $attemptId, $runGeneration): void {
                $tenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->first();
                $attempt = TenantProvisioningAttempt::query()->whereKey($attemptId)->lockForUpdate()->first();
                $credential = is_string($tenantId)
                    ? TenantDatabaseCredential::query()->whereKey($tenantId)->lockForUpdate()->first()
                    : null;

                if (! $this->matchesCurrentAttempt($tenant, $attempt, $attemptId, $runGeneration)
                    || $credential === null
                    || $attempt->state !== ProvisioningAttemptState::Running
                    || $attempt->stage !== ProvisioningStage::Verified
                    || ! hash_equals($attemptId, (string) $credential->issued_for_attempt_id)
                    || (int) $credential->issued_for_run_generation !== $runGeneration
                    || (int) $credential->credential_generation < 1
                ) {
                    throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
                }

                $domain = $this->domainFor($tenant);
                try {
                    $tenant->domains()->firstOrCreate(['domain' => $domain]);
                } catch (DomainOccupiedByOtherTenantException) {
                    throw new TenantProvisioningException(
                        ProvisioningErrorCode::DomainCreateFailed,
                    );
                } catch (QueryException $exception) {
                    if ((string) ($exception->errorInfo[0] ?? '') === '23000'
                        && (int) ($exception->errorInfo[1] ?? 0) === 1062
                    ) {
                        throw new TenantProvisioningException(
                            ProvisioningErrorCode::DomainCreateFailed,
                        );
                    }

                    throw $exception;
                }

                $desiredStatus = in_array($tenant->requested_status, ['active', 'inactive'], true)
                    ? $tenant->requested_status
                    : 'inactive';
                $completedAt = now();

                $attempt->forceFill([
                    'state' => ProvisioningAttemptState::Succeeded,
                    'desired_status' => $desiredStatus,
                    'error_code' => null,
                    'failed_at' => null,
                    'completed_at' => $completedAt,
                ])->save();
                $tenant->forceFill([
                    'status' => $desiredStatus,
                    'provisioned_at' => $completedAt,
                    'provisioning_error' => null,
                    'provisioning_failed_at' => null,
                ])->save();
            });
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(ProvisioningErrorCode::UnexpectedFailure, $exception);
        }
    }

    private function checkpoint(
        string $attemptId,
        int $runGeneration,
        ProvisioningStage $stage,
        ?TenantDatabaseCredential $credential = null,
    ): void {
        $tenantId = TenantProvisioningAttempt::query()->whereKey($attemptId)->value('tenant_id');

        DB::connection('central')->transaction(function () use (
            $tenantId,
            $attemptId,
            $runGeneration,
            $stage,
            $credential,
        ): void {
            $tenant = is_string($tenantId)
                ? Tenant::query()->whereKey($tenantId)->lockForUpdate()->first()
                : null;
            $attempt = TenantProvisioningAttempt::query()->whereKey($attemptId)->lockForUpdate()->first();
            $lockedCredential = $credential === null || ! is_string($tenantId)
                ? null
                : TenantDatabaseCredential::query()->whereKey($tenantId)->lockForUpdate()->first();

            if (! $this->matchesCurrentAttempt($tenant, $attempt, $attemptId, $runGeneration)
                || $attempt->state !== ProvisioningAttemptState::Running
                || ($credential !== null
                    && ($lockedCredential === null
                        || ! hash_equals(
                            (string) $credential->issued_for_attempt_id,
                            (string) $lockedCredential->issued_for_attempt_id,
                        )
                        || (int) $credential->credential_generation !== (int) $lockedCredential->credential_generation
                        || ! hash_equals($attemptId, (string) $lockedCredential->issued_for_attempt_id)
                        || (int) $lockedCredential->issued_for_run_generation !== $runGeneration))
            ) {
                throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
            }

            if ($this->stageRank($attempt->stage) >= $this->stageRank($stage)) {
                return;
            }

            $attempt->forceFill([
                'stage' => $stage,
                $this->stageTimestamp($stage) => now(),
            ])->save();
        });
    }

    private function requireCurrentAttempt(string $attemptId, int $runGeneration): TenantProvisioningAttempt
    {
        $attempt = $this->currentAttempt($attemptId, $runGeneration);
        if ($attempt === null) {
            throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
        }

        return $attempt;
    }

    private function requireCurrentAttemptWithLock(
        string $attemptId,
        int $runGeneration,
    ): TenantProvisioningAttempt {
        $attempt = $this->requireCurrentAttempt($attemptId, $runGeneration);
        $this->provisioningLock->assertOwned($attempt->tenant);

        return $attempt;
    }

    private function verifiedOtherTenant(Tenant $tenant): ?Tenant
    {
        $candidates = Tenant::query()
            ->whereKeyNot($tenant->getTenantKey())
            ->whereNotNull('provisioned_at')
            ->whereHas('currentProvisioningAttempt', function ($query): void {
                $query
                    ->where('state', ProvisioningAttemptState::Succeeded->value)
                    ->where('stage', ProvisioningStage::Verified->value)
                    ->whereNotNull('verified_at')
                    ->whereNotNull('completed_at');
            })
            ->with(['currentProvisioningAttempt', 'runtimeDatabaseCredential'])
            ->get();

        $this->databaseManager->setConnection('tenant_provisioner');

        foreach ($candidates as $candidate) {
            $attempt = $candidate->currentProvisioningAttempt;
            $credential = $candidate->runtimeDatabaseCredential;

            if ($attempt === null
                || $credential === null
                || ! hash_equals(
                    (string) $attempt->getKey(),
                    (string) $credential->issued_for_attempt_id,
                )
                || (int) $credential->issued_for_run_generation !== (int) $attempt->run_generation
                || ! $this->databaseManager->databaseExists(
                    MySqlTenantIdentifier::databaseNameFor($candidate),
                )
            ) {
                continue;
            }

            return $candidate;
        }

        return null;
    }

    private function currentAttempt(string $attemptId, int $runGeneration): ?TenantProvisioningAttempt
    {
        $attempt = TenantProvisioningAttempt::query()->with('tenant')->whereKey($attemptId)->first();

        if ($attempt === null
            || $attempt->tenant === null
            || (string) $attempt->tenant->current_provisioning_attempt_id !== $attemptId
            || (int) $attempt->run_generation !== $runGeneration
            || $attempt->state !== ProvisioningAttemptState::Running
            || $attempt->workflow !== ProvisioningWorkflow::Provisioning
        ) {
            return null;
        }

        return $attempt;
    }

    private function matchesCurrentAttempt(
        ?Tenant $tenant,
        ?TenantProvisioningAttempt $attempt,
        string $attemptId,
        int $runGeneration,
    ): bool {
        return $tenant !== null
            && $attempt !== null
            && (string) $attempt->tenant_id === (string) $tenant->getTenantKey()
            && (string) $tenant->current_provisioning_attempt_id === $attemptId
            && (string) $attempt->getKey() === $attemptId
            && (int) $attempt->run_generation === $runGeneration
            && $attempt->workflow === ProvisioningWorkflow::Provisioning;
    }

    private function stageRank(ProvisioningStage $stage): int
    {
        return match ($stage) {
            ProvisioningStage::Pending => 0,
            ProvisioningStage::Claimed => 1,
            ProvisioningStage::DatabaseCreated => 2,
            ProvisioningStage::Migrated => 3,
            ProvisioningStage::RuntimeGranted => 4,
            ProvisioningStage::AdminCreated => 5,
            ProvisioningStage::Verified => 6,
            ProvisioningStage::DataCopied => throw new TenantProvisioningException(
                ProvisioningErrorCode::WorkflowMismatch,
            ),
        };
    }

    private function stageTimestamp(ProvisioningStage $stage): string
    {
        return match ($stage) {
            ProvisioningStage::Claimed => 'claimed_at',
            ProvisioningStage::DatabaseCreated => 'database_created_at',
            ProvisioningStage::Migrated => 'migrated_at',
            ProvisioningStage::RuntimeGranted => 'runtime_granted_at',
            ProvisioningStage::AdminCreated => 'admin_created_at',
            ProvisioningStage::Verified => 'verified_at',
            ProvisioningStage::Pending,
            ProvisioningStage::DataCopied => throw new RuntimeException('Invalid provisioning checkpoint.'),
        };
    }

    private function domainFor(Tenant $tenant): string
    {
        $centralDomain = strtolower((string) config('app.central_domain', 'localhost'));
        $tenantLabel = (string) $tenant->getTenantKey();
        $domain = $tenantLabel.'.'.$centralDomain;

        if (! $this->validDomainLabels($centralDomain)
            || ! $this->validDomainLabel($tenantLabel)
            || mb_strlen($domain) > 253
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::DomainCreateFailed);
        }

        return $domain;
    }

    private function validDomainLabels(string $domain): bool
    {
        if ($domain === '' || str_contains($domain, '..')) {
            return false;
        }

        foreach (explode('.', $domain) as $label) {
            if (! $this->validDomainLabel($label)) {
                return false;
            }
        }

        return true;
    }

    private function validDomainLabel(string $label): bool
    {
        return mb_strlen($label) <= 63
            && preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/D', $label) === 1;
    }

    private function logFailure(
        string $attemptId,
        int $runGeneration,
        ProvisioningErrorCode $errorCode,
        Throwable $exception,
    ): void {
        $attempt = null;
        try {
            $attempt = TenantProvisioningAttempt::query()
                ->select(['id', 'tenant_id', 'stage'])
                ->whereKey($attemptId)
                ->first();
        } catch (Throwable) {
            // Keep logging available when the central database is unavailable.
        }

        $technicalException = $exception instanceof TenantProvisioningException
            ? ($exception->getPrevious() ?? $exception)
            : $exception;
        $context = [
            'tenant_id' => $attempt?->tenant_id,
            'attempt_id' => $attemptId,
            'run_generation' => $runGeneration,
            'stage' => $attempt?->stage?->value,
            'error_code' => $errorCode->value,
            'exception_type' => $technicalException::class,
        ];

        if ($technicalException instanceof QueryException) {
            $context['sql_state'] = (string) ($technicalException->errorInfo[0] ?? '');
            $context['driver_code'] = (int) ($technicalException->errorInfo[1] ?? 0);
        }

        try {
            Log::error('Tenant provisioning stage failed.', $context);
        } catch (Throwable) {
            // Logging failure must not leak or replace the safe worker error.
        }
    }

    private function endTenancyBestEffort(string $attemptId, int $runGeneration): void
    {
        try {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        } catch (Throwable $exception) {
            $this->logFailure(
                $attemptId,
                $runGeneration,
                ProvisioningErrorCode::UnexpectedFailure,
                $exception,
            );
        }
    }
}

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
use App\Models\TenantDataCopy;
use App\Models\TenantProvisioningAttempt;
use App\Services\Tenancy\CutoverEvidenceAuthenticator;
use App\Services\Tenancy\LegacyCopyAdministrator;
use App\Services\Tenancy\LegacyCopyState;
use App\Services\Tenancy\TenantCopyManifest;
use App\Services\Tenancy\TenantCopyPreflight;
use App\Services\Tenancy\TenantCopyVerifier;
use App\Services\Tenancy\TenantDataCopier;
use App\Services\Tenancy\TenantSchemaDeploymentRecorder;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\LegacyCopySourceBarrier;
use App\Tenancy\LegacyCopySourceSnapshot;
use App\Tenancy\MySqlRuntimeAccountManager;
use App\Tenancy\MySqlTenantProvisioningLock;
use App\Tenancy\SafeMySqlDatabaseManager;
use App\Tenancy\ScopedIssuedTenantConnection;
use App\Tenancy\TenantDatabaseOwnershipMarker;
use App\Tenancy\TenantMigrationRunner;
use App\Tenancy\TenantRuntimeCredentialIssuer;
use App\Tenancy\TenantRuntimePrivilegeVerifier;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CopyLegacyTenantData
{
    private string $failurePhase = 'not_started';

    public function __construct(
        private readonly TenantCopyManifest $manifest,
        private readonly TenantCopyPreflight $preflight,
        private readonly TenantCopyVerifier $verifier,
        private readonly CutoverEvidenceAuthenticator $cutoverEvidence,
        private readonly TenantDataCopier $copier,
        private readonly LegacyCopyAdministrator $administrator,
        private readonly LegacyCopySourceSnapshot $sourceSnapshot,
        private readonly LegacyCopySourceBarrier $sourceBarrier,
        private readonly StartLegacyTenantCopy $starter,
        private readonly LegacyCopyState $state,
        private readonly SafeMySqlDatabaseManager $databaseManager,
        private readonly TenantDatabaseOwnershipMarker $ownershipMarker,
        private readonly TenantMigrationRunner $migrationRunner,
        private readonly TenantRuntimeCredentialIssuer $credentialIssuer,
        private readonly MySqlRuntimeAccountManager $runtimeAccountManager,
        private readonly TenantRuntimePrivilegeVerifier $privilegeVerifier,
        private readonly ScopedIssuedTenantConnection $issuedConnection,
        private readonly MySqlTenantProvisioningLock $provisioningLock,
        private readonly TenantSchemaDeploymentRecorder $schemaDeployment,
    ) {}

    public function copy(
        Tenant $tenant,
        int $chunkSize,
        bool $resume = false,
        bool $force = false,
    ): TenantDataCopy {
        return $this->provisioningLock->withGlobalLock(
            fn (): TenantDataCopy => $this->copyWhileGlobalLockHeld($tenant, $chunkSize, $resume, $force),
        );
    }

    public function copyWhileGlobalLockHeld(
        Tenant $tenant,
        int $chunkSize,
        bool $resume = false,
        bool $force = false,
    ): TenantDataCopy {
        $this->failurePhase = 'maintenance_guard';

        if (! app()->isDownForMaintenance()) {
            throw new TenantProvisioningException(ProvisioningErrorCode::CopyPreflightFailed);
        }
        $this->sourceBarrier->assertHeld();

        return $this->provisioningLock->withTenantLockWhileGlobalHeld(
            $tenant,
            function () use ($tenant, $resume, $force, $chunkSize): TenantDataCopy {
                $this->lockCompletedRuntimeIfPresent($tenant);
                $this->failurePhase = 'initial_source_evidence';
                $baseline = $this->readSourceEvidence((string) $tenant->getTenantKey());
                $this->failurePhase = 'start_lifecycle';
                $lifecycle = $this->starter->start(
                    $tenant,
                    $baseline['snapshot'],
                    $baseline['administrator'],
                    $this->manifest->schemaVersion(),
                    $resume,
                    $force,
                );
                $attemptId = (string) $lifecycle['attempt']->getKey();
                $runGeneration = (int) $lifecycle['attempt']->run_generation;

                try {
                    $this->failurePhase = 'claim_lifecycle';
                    $claimed = $this->state->claim($attemptId, $runGeneration);
                    if ($claimed === null) {
                        $this->finalizeCompletedAvailability(
                            $lifecycle['attempt'],
                            $lifecycle['copy'],
                        );

                        return $lifecycle['copy']->fresh();
                    }

                    $this->assertCurrentSource($attemptId, $runGeneration, 'pre_destination');
                    $this->failurePhase = 'create_database';
                    $this->createOrAssertDatabase($attemptId, $runGeneration);
                    $this->failurePhase = 'migrate';
                    $this->migrate($attemptId, $runGeneration);
                    $this->failurePhase = 'grant_runtime';
                    $credential = $this->grantRuntimeAccess($attemptId, $runGeneration);
                    $lifecycle = $this->state->current($attemptId, $runGeneration);
                    $this->issuedConnection->runForRunning(
                        $lifecycle['tenant'],
                        $lifecycle['attempt'],
                        $credential,
                        function (string $targetConnection, Connection $connection) use (
                            $attemptId,
                            $runGeneration,
                            $chunkSize,
                            $credential,
                        ): void {
                            $session = $connection->selectOne(
                                'SELECT CONNECTION_ID() AS connection_id',
                            );
                            $sessionId = (int) ($session->connection_id ?? 0);
                            $lifecycle = $this->state->current($attemptId, $runGeneration);
                            $this->runtimeAccountManager->lockForLegacyCopy(
                                $lifecycle['tenant'],
                                $lifecycle['attempt'],
                                $credential,
                                $sessionId,
                            );
                            $this->provisioningLock->assertOwned($lifecycle['tenant']);

                            $this->failurePhase = 'copy_and_verify_data';
                            $this->copyAndVerifyData(
                                $attemptId,
                                $runGeneration,
                                $chunkSize,
                                $credential,
                                $targetConnection,
                            );
                            $this->failurePhase = 'verify_lifecycle';
                            $this->verifyLifecycleEvidence(
                                $attemptId,
                                $runGeneration,
                                $credential,
                                $targetConnection,
                                $connection,
                            );
                            $this->assertCurrentSource($attemptId, $runGeneration, 'final');
                            $this->failurePhase = 'complete_locked';
                            $this->complete($attemptId, $runGeneration);
                            $lifecycle = $this->completedLifecycle(
                                Tenant::query()->findOrFail(
                                    $lifecycle['tenant']->getTenantKey(),
                                ),
                            );
                            $this->failurePhase = 'activate_completed';
                            $this->unlockVerifyAndActivate($lifecycle);
                        },
                    );
                } catch (TenantProvisioningException $exception) {
                    if (! in_array($exception->errorCode, [
                        ProvisioningErrorCode::AttemptConflict,
                        ProvisioningErrorCode::WorkflowMismatch,
                    ], true)) {
                        $this->state->recordFailure(
                            $attemptId,
                            $runGeneration,
                            $exception->errorCode,
                        );
                    }
                    $this->logFailure($attemptId, $runGeneration, $exception);

                    throw new TenantProvisioningException($exception->errorCode);
                } catch (Throwable $exception) {
                    $safeException = new TenantProvisioningException(
                        ProvisioningErrorCode::CopyFailed,
                        $exception,
                    );
                    $this->state->recordFailure(
                        $attemptId,
                        $runGeneration,
                        ProvisioningErrorCode::CopyFailed,
                    );
                    $this->logFailure($attemptId, $runGeneration, $safeException);

                    throw new TenantProvisioningException(ProvisioningErrorCode::CopyFailed);
                }

                return TenantDataCopy::query()
                    ->where('provisioning_attempt_id', $attemptId)
                    ->firstOrFail();
            },
        );
    }

    /**
     * Dry-run never creates lifecycle rows, databases, markers, accounts, or data.
     *
     * @return array{snapshot: array{counts: array<string, int>, checksums: array<string, string>}, administrator: array{id: int, password_hash: string}}
     */
    public function inspectSource(Tenant $tenant): array
    {
        return $this->readSourceEvidence((string) $tenant->getTenantKey());
    }

    /** @return array{counts: array<string, int>, checksums: array<string, string>} */
    public function dryRun(Tenant $tenant): array
    {
        $copy = TenantDataCopy::query()
            ->where('tenant_id', $tenant->getTenantKey())
            ->first();
        $attempt = $tenant->currentProvisioningAttempt()->first();
        $credential = $tenant->runtimeDatabaseCredential()->first();

        if ($copy === null
            || $attempt === null
            || $credential === null
            || $attempt->workflow !== ProvisioningWorkflow::LegacyCopy
            || $attempt->state !== ProvisioningAttemptState::Succeeded
            || $attempt->stage !== ProvisioningStage::Verified
            || ! hash_equals((string) $attempt->getKey(), (string) $copy->run_uuid)
            || ! hash_equals((string) $attempt->getKey(), (string) $copy->provisioning_attempt_id)
            || ! hash_equals((string) $attempt->getKey(), (string) $credential->issued_for_attempt_id)
            || (int) $credential->issued_for_run_generation !== (int) $attempt->run_generation
            || (int) $attempt->run_generation !== (int) $copy->run_generation
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::CopyPreflightFailed);
        }

        $this->databaseManager->setConnection('tenant_provisioner');
        if (! $this->databaseManager->databaseExists(MySqlTenantIdentifier::databaseNameFor($tenant))) {
            throw new TenantProvisioningException(ProvisioningErrorCode::CopyPreflightFailed);
        }

        $this->ownershipMarker->assertOwnedBy(
            DB::connection('tenant_provisioner'),
            $tenant,
            TenantDatabaseOwnerKind::LegacyCopy,
            (string) $attempt->getKey(),
        );

        return $this->sourceSnapshot->run(function (string $sourceConnection) use (
            $tenant,
            $copy,
            $attempt,
            $credential,
        ): array {
            $this->preflight->assertGlobalOwnership($sourceConnection);
            $this->assertSourceEvidence($tenant, $copy, $attempt, $sourceConnection);
            $this->migrationRunner->inspectReadOnly(
                $tenant,
                function (string $targetConnection) use (
                    $tenant,
                    $attempt,
                    $copy,
                    $credential,
                    $sourceConnection,
                ): void {
                    $migrationEvidence = $this->migrationRunner->verifyConnection(
                        $targetConnection,
                    );
                    $lifecycle = compact('tenant', 'attempt', 'copy', 'credential');
                    $evidence = $this->verifyCutoverEvidence(
                        $lifecycle,
                        $sourceConnection,
                        $targetConnection,
                        null,
                        $migrationEvidence,
                    );
                    $this->assertStoredCutoverEvidence($lifecycle, $evidence);
                },
            );

            return $this->verifier->sourceSnapshot(
                (string) $tenant->getTenantKey(),
                $sourceConnection,
            );
        });
    }

    public function assertGlobalPreconditions(): void
    {
        $this->sourceSnapshot->run(
            fn (string $sourceConnection) => $this->preflight->assertGlobalOwnership(
                $sourceConnection,
            ),
        );
        $this->runtimeAccountManager->assertRotationCapability();
    }

    public function assertCompleted(Tenant $tenant): void
    {
        $this->sourceBarrier->assertHeld();
        $lifecycle = $this->completedLifecycle($tenant);

        $this->provisioningLock->run($tenant, function () use ($lifecycle): void {
            $tenant = $lifecycle['tenant'];
            $attempt = $lifecycle['attempt'];
            $copy = $lifecycle['copy'];
            $credential = $lifecycle['credential'];

            $this->sourceSnapshot->run(function (string $sourceConnection) use (
                $tenant,
                $attempt,
                $copy,
                $credential,
            ): void {
                $this->issuedConnection->runForCompleted(
                    $tenant,
                    $attempt,
                    $credential,
                    function (string $targetConnection, Connection $connection) use (
                        $tenant,
                        $attempt,
                        $copy,
                        $credential,
                        $sourceConnection,
                    ): void {
                        $evidence = $this->verifyCutoverEvidence(
                            compact('tenant', 'attempt', 'copy', 'credential'),
                            $sourceConnection,
                            $targetConnection,
                            $connection,
                        );
                        $this->assertStoredCutoverEvidence(
                            compact('tenant', 'attempt', 'copy', 'credential'),
                            $evidence,
                        );
                    },
                );
            });

            $this->provisioningLock->assertOwned($tenant);

            if (! $tenant->domains()->exists()) {
                throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
            }
        });
    }

    private function createOrAssertDatabase(string $attemptId, int $runGeneration): void
    {
        $lifecycle = $this->state->current($attemptId, $runGeneration);
        $tenant = $lifecycle['tenant'];
        $connection = DB::connection('tenant_provisioner');
        $connection->disableQueryLog();
        $this->databaseManager->setConnection('tenant_provisioner');
        $database = MySqlTenantIdentifier::databaseNameFor($tenant);

        if ($this->databaseManager->databaseExists($database)) {
            $this->ownershipMarker->assertOwnedBy(
                $connection,
                $tenant,
                TenantDatabaseOwnerKind::LegacyCopy,
                $attemptId,
            );
        } else {
            try {
                $this->databaseManager->createDatabase($tenant);
                $this->ownershipMarker->create(
                    $connection,
                    $tenant,
                    TenantDatabaseOwnerKind::LegacyCopy,
                    $attemptId,
                );
            } catch (TenantProvisioningException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                throw new TenantProvisioningException(
                    ProvisioningErrorCode::DatabaseCreateFailed,
                    $exception,
                );
            }
        }

        $this->provisioningLock->assertOwned($tenant);
        $this->state->checkpoint(
            $attemptId,
            $runGeneration,
            ProvisioningStage::DatabaseCreated,
        );
    }

    private function migrate(string $attemptId, int $runGeneration): void
    {
        $lifecycle = $this->state->current($attemptId, $runGeneration);
        $this->migrationRunner->migrate($lifecycle['tenant']);
        $this->provisioningLock->assertOwned($lifecycle['tenant']);
        $this->state->checkpoint($attemptId, $runGeneration, ProvisioningStage::Migrated);
    }

    private function grantRuntimeAccess(
        string $attemptId,
        int $runGeneration,
    ): TenantDatabaseCredential {
        $lifecycle = $this->state->current($attemptId, $runGeneration);
        $existing = $lifecycle['tenant']->runtimeDatabaseCredential()->first();
        $rotate = (bool) $lifecycle['copy']->target_reset_required
            || ($existing !== null
                && ((string) $existing->issued_for_attempt_id !== $attemptId
                    || (int) $existing->issued_for_run_generation !== $runGeneration));

        if ($existing !== null
            && ((string) $existing->issued_for_attempt_id !== $attemptId
                || (int) $existing->issued_for_run_generation !== $runGeneration)
        ) {
            $this->runtimeAccountManager->revokeForRotation(
                $lifecycle['tenant'],
                $existing,
                $lifecycle['attempt'],
            );
        }

        $credential = $this->credentialIssuer->issueFor(
            $lifecycle['tenant'],
            $lifecycle['attempt'],
            $rotate,
        );
        $this->runtimeAccountManager->grant($lifecycle['tenant'], $credential);
        $this->provisioningLock->assertOwned($lifecycle['tenant']);
        $this->state->checkpoint(
            $attemptId,
            $runGeneration,
            ProvisioningStage::RuntimeGranted,
            [],
            $credential,
        );

        return $credential->fresh();
    }

    private function copyAndVerifyData(
        string $attemptId,
        int $runGeneration,
        int $chunkSize,
        TenantDatabaseCredential $credential,
        string $targetConnection,
    ): void {
        $this->sourceSnapshot->run(function (string $sourceConnection) use (
            $attemptId,
            $runGeneration,
            $chunkSize,
            $credential,
            $targetConnection,
        ): void {
            $lifecycle = $this->state->current($attemptId, $runGeneration);
            $tenant = $lifecycle['tenant'];
            $copy = $lifecycle['copy'];
            $this->assertSourceEvidence($tenant, $copy, $lifecycle['attempt'], $sourceConnection);
            $this->preflight->inspectTarget($targetConnection, $sourceConnection);
            $this->migrationRunner->verify($tenant);

            if ($copy->target_reset_required) {
                $this->copier->clearTarget($targetConnection);
                $copy = $this->state->updateCopy($attemptId, $runGeneration, [
                    'target_reset_required' => false,
                ]);
            } elseif (($copy->progress ?? []) !== []) {
                $this->verifier->verifyCheckpoint(
                    $copy,
                    (string) $tenant->getTenantKey(),
                    $sourceConnection,
                    $targetConnection,
                );
            } elseif ($this->copier->targetContainsData($targetConnection)) {
                throw new TenantProvisioningException(ProvisioningErrorCode::CopyFailed);
            }

            try {
                $copy = $this->copier->copy(
                    $copy,
                    (string) $tenant->getTenantKey(),
                    $chunkSize,
                    $sourceConnection,
                    $targetConnection,
                    fn (array $values): TenantDataCopy => $this->state->updateCopy(
                        $attemptId,
                        $runGeneration,
                        $values,
                    ),
                );
                $this->migrationRunner->synchronizeAutoIncrement(
                    $tenant,
                    $this->verifier->sourceAutoIncrementMinimums($sourceConnection),
                );
                $verification = $this->verifier->verify(
                    (string) $tenant->getTenantKey(),
                    $sourceConnection,
                    $targetConnection,
                );
            } catch (TenantProvisioningException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                throw new TenantProvisioningException(
                    ProvisioningErrorCode::CopyFailed,
                    $exception,
                );
            }

            $this->assertSnapshotMatchesCopy($copy, $verification);
            $this->verifyCopiedAdministrator(
                $targetConnection,
                $copy,
                $credential->issuedForAttempt()->firstOrFail(),
            );
            $this->provisioningLock->assertOwned($tenant);
            $this->state->checkpoint(
                $attemptId,
                $runGeneration,
                ProvisioningStage::DataCopied,
                [
                    'status' => 'verified',
                    'target_counts' => $verification['target_counts'],
                    'target_checksums' => $verification['target_checksums'],
                    'verified_credential_generation' => (int) $credential->credential_generation,
                    'verified_at' => now(),
                ],
                $credential,
            );
        });
    }

    private function verifyLifecycleEvidence(
        string $attemptId,
        int $runGeneration,
        TenantDatabaseCredential $credential,
        string $targetConnection,
        Connection $connection,
    ): void {
        $lifecycle = $this->state->current($attemptId, $runGeneration);
        $lifecycle['credential'] = $credential;
        $evidence = $this->sourceSnapshot->run(function (string $sourceConnection) use (
            $lifecycle,
            $targetConnection,
            $connection,
        ): array {
            return $this->verifyCutoverEvidence(
                $lifecycle,
                $sourceConnection,
                $targetConnection,
                $connection,
            );
        });
        $evidenceRecord = $this->cutoverEvidence->record(
            $lifecycle['tenant'],
            $lifecycle['attempt'],
            $evidence,
        );
        $this->schemaDeployment->record(
            $lifecycle['tenant'],
            $lifecycle['attempt'],
        );
        $this->provisioningLock->assertOwned($lifecycle['tenant']);
        $this->state->checkpoint(
            $attemptId,
            $runGeneration,
            ProvisioningStage::Verified,
            [
                'cutover_evidence_id' => (string) $evidenceRecord->getKey(),
            ],
            $credential,
        );
    }

    private function complete(string $attemptId, int $runGeneration): void
    {
        $this->sourceBarrier->assertHeld();
        DB::connection('central')->transaction(function () use ($attemptId, $runGeneration): void {
            $tenantId = TenantProvisioningAttempt::query()->whereKey($attemptId)->value('tenant_id');
            $tenant = is_string($tenantId)
                ? Tenant::query()->whereKey($tenantId)->lockForUpdate()->first()
                : null;
            $attempt = TenantProvisioningAttempt::query()->whereKey($attemptId)->lockForUpdate()->first();
            $copy = TenantDataCopy::query()
                ->where('provisioning_attempt_id', $attemptId)
                ->lockForUpdate()
                ->first();
            $credential = is_string($tenantId)
                ? TenantDatabaseCredential::query()->whereKey($tenantId)->lockForUpdate()->first()
                : null;

            if ($tenant === null
                || $attempt === null
                || $copy === null
                || $credential === null
                || $attempt->workflow !== ProvisioningWorkflow::LegacyCopy
                || $attempt->state !== ProvisioningAttemptState::Running
                || $attempt->stage !== ProvisioningStage::Verified
                || (int) $attempt->run_generation !== $runGeneration
                || (int) $copy->run_generation !== $runGeneration
                || ! hash_equals($attemptId, (string) $tenant->current_provisioning_attempt_id)
                || ! hash_equals($attemptId, (string) $copy->run_uuid)
                || ! hash_equals($attemptId, (string) $copy->provisioning_attempt_id)
                || ! hash_equals($attemptId, (string) $credential->issued_for_attempt_id)
                || (int) $credential->issued_for_run_generation !== $runGeneration
                || (int) $copy->verified_credential_generation !== (int) $credential->credential_generation
                || $copy->status !== 'verified'
                || ! $this->cutoverEvidence->isAuthenticAndBound(
                    $tenant,
                    $attempt,
                    $credential,
                    $copy,
                )
                || ! $this->mapsAreIdentical($copy->source_counts, $copy->target_counts)
                || ! $this->mapsAreIdentical($copy->source_checksums, $copy->target_checksums)
                || ! $tenant->domains()->exists()
            ) {
                throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
            }

            $desiredStatus = $tenant->requested_status === 'active' ? 'active' : 'inactive';
            $completedAt = now();
            $attempt->forceFill([
                'state' => ProvisioningAttemptState::Succeeded,
                'desired_status' => $desiredStatus,
                'error_code' => null,
                'failed_at' => null,
                'completed_at' => $completedAt,
            ])->save();
            $copy->forceFill([
                'status' => 'completed',
                'completed_at' => $completedAt,
                'failed_at' => null,
                'error' => null,
            ])->save();
            $tenant->forceFill([
                'status' => 'inactive',
                'provisioned_at' => $completedAt,
                'provisioning_error' => null,
                'provisioning_failed_at' => null,
            ])->save();
        });
    }

    /**
     * @param array{
     *     tenant: Tenant,
     *     attempt: TenantProvisioningAttempt,
     *     copy: TenantDataCopy,
     *     credential: TenantDatabaseCredential
     * } $lifecycle
     */
    private function activateCompleted(array $lifecycle): void
    {
        $this->sourceBarrier->assertHeld();
        DB::connection('central')->transaction(function () use ($lifecycle): void {
            $tenant = Tenant::query()
                ->whereKey($lifecycle['tenant']->getTenantKey())
                ->lockForUpdate()
                ->first();
            $attempt = TenantProvisioningAttempt::query()
                ->whereKey($lifecycle['attempt']->getKey())
                ->lockForUpdate()
                ->first();
            $copy = TenantDataCopy::query()
                ->where('provisioning_attempt_id', $lifecycle['attempt']->getKey())
                ->lockForUpdate()
                ->first();
            $credential = TenantDatabaseCredential::query()
                ->whereKey($lifecycle['tenant']->getTenantKey())
                ->lockForUpdate()
                ->first();

            if ($tenant === null
                || $attempt === null
                || $copy === null
                || $credential === null
                || $attempt->workflow !== ProvisioningWorkflow::LegacyCopy
                || $attempt->state !== ProvisioningAttemptState::Succeeded
                || $attempt->stage !== ProvisioningStage::Verified
                || $copy->status !== 'completed'
                || ! hash_equals(
                    (string) $tenant->current_provisioning_attempt_id,
                    (string) $attempt->getKey(),
                )
                || ! hash_equals(
                    (string) $attempt->getKey(),
                    (string) $copy->provisioning_attempt_id,
                )
                || ! hash_equals(
                    (string) $attempt->getKey(),
                    (string) $credential->issued_for_attempt_id,
                )
                || (int) $credential->issued_for_run_generation !== (int) $attempt->run_generation
                || (int) $copy->run_generation !== (int) $attempt->run_generation
                || (int) $copy->verified_credential_generation !== (int) $credential->credential_generation
            ) {
                throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
            }

            $tenant->forceFill([
                'status' => $tenant->requested_status === 'active' ? 'active' : 'inactive',
                'provisioning_error' => null,
                'provisioning_failed_at' => null,
            ])->save();
        });
    }

    private function finalizeCompletedAvailability(
        TenantProvisioningAttempt $attempt,
        TenantDataCopy $copy,
    ): void {
        $tenant = Tenant::query()->findOrFail($attempt->tenant_id);
        $lifecycle = $this->completedLifecycle($tenant);

        if (! hash_equals((string) $copy->getKey(), (string) $lifecycle['copy']->getKey())) {
            throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
        }

        $this->runtimeAccountManager->lockCompletedLegacyCopy(
            $lifecycle['tenant'],
            $lifecycle['attempt'],
            $lifecycle['credential'],
        );
        $this->verifyCompletedLive($lifecycle);
        $this->unlockVerifyAndActivate($lifecycle);
    }

    private function lockCompletedRuntimeIfPresent(Tenant $tenant): void
    {
        $tenant = $tenant->fresh([
            'currentProvisioningAttempt',
            'dataCopy',
            'runtimeDatabaseCredential',
        ]);
        $attempt = $tenant?->currentProvisioningAttempt;
        $copy = $tenant?->dataCopy;
        $credential = $tenant?->runtimeDatabaseCredential;

        if (! $tenant instanceof Tenant
            || ! $attempt instanceof TenantProvisioningAttempt
            || ! $copy instanceof TenantDataCopy
            || ! $credential instanceof TenantDatabaseCredential
            || $attempt->workflow !== ProvisioningWorkflow::LegacyCopy
            || $attempt->state !== ProvisioningAttemptState::Succeeded
            || $attempt->stage !== ProvisioningStage::Verified
            || $copy->status !== 'completed'
        ) {
            return;
        }

        $this->runtimeAccountManager->lockCompletedLegacyCopy(
            $tenant,
            $attempt,
            $credential,
        );
        DB::connection('central')->transaction(function () use ($tenant, $attempt): void {
            $lockedTenant = Tenant::query()
                ->whereKey($tenant->getTenantKey())
                ->lockForUpdate()
                ->first();
            $lockedAttempt = TenantProvisioningAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedTenant === null
                || $lockedAttempt === null
                || $lockedAttempt->state !== ProvisioningAttemptState::Succeeded
                || ! hash_equals(
                    (string) $lockedTenant->current_provisioning_attempt_id,
                    (string) $lockedAttempt->getKey(),
                )
            ) {
                throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
            }

            $lockedTenant->forceFill(['status' => 'inactive'])->save();
        });
    }

    /**
     * @param array{
     *     tenant: Tenant,
     *     attempt: TenantProvisioningAttempt,
     *     copy: TenantDataCopy,
     *     credential: TenantDatabaseCredential
     * } $lifecycle
     */
    private function verifyCompletedLive(array $lifecycle): void
    {
        $this->sourceBarrier->assertHeld();
        $this->ownershipMarker->assertOwnedBy(
            DB::connection('tenant_provisioner'),
            $lifecycle['tenant'],
            TenantDatabaseOwnerKind::LegacyCopy,
            (string) $lifecycle['attempt']->getKey(),
        );
        $this->migrationRunner->verify($lifecycle['tenant']);
        $this->sourceSnapshot->run(function (string $sourceConnection) use ($lifecycle): void {
            $this->preflight->assertGlobalOwnership($sourceConnection);
            $this->assertSourceEvidence(
                $lifecycle['tenant'],
                $lifecycle['copy'],
                $lifecycle['attempt'],
                $sourceConnection,
            );
            $this->migrationRunner->inspectReadOnly(
                $lifecycle['tenant'],
                function (string $targetConnection) use (
                    $lifecycle,
                    $sourceConnection,
                ): void {
                    $this->preflight->inspectTarget($targetConnection, $sourceConnection);
                    $verification = $this->verifier->verify(
                        (string) $lifecycle['tenant']->getTenantKey(),
                        $sourceConnection,
                        $targetConnection,
                        false,
                    );
                    $this->assertSnapshotMatchesCopy($lifecycle['copy'], $verification);

                    if (! $this->mapsAreIdentical(
                        $lifecycle['copy']->target_counts,
                        $verification['target_counts'],
                    ) || ! $this->mapsAreIdentical(
                        $lifecycle['copy']->target_checksums,
                        $verification['target_checksums'],
                    )) {
                        throw new TenantProvisioningException(
                            ProvisioningErrorCode::VerificationFailed,
                        );
                    }

                    $this->verifyCopiedAdministrator(
                        $targetConnection,
                        $lifecycle['copy'],
                        $lifecycle['attempt'],
                    );
                },
            );
        });
    }

    /**
     * @param array{
     *     tenant: Tenant,
     *     attempt: TenantProvisioningAttempt,
     *     copy: TenantDataCopy,
     *     credential: TenantDatabaseCredential
     * } $lifecycle
     */
    private function unlockVerifyAndActivate(array $lifecycle): void
    {
        try {
            $this->runtimeAccountManager->unlockAfterLegacyCopy(
                $lifecycle['tenant'],
                $lifecycle['attempt'],
                $lifecycle['credential'],
            );
            $this->sourceSnapshot->run(function (string $sourceConnection) use ($lifecycle): void {
                $this->issuedConnection->runForCompleted(
                    $lifecycle['tenant'],
                    $lifecycle['attempt'],
                    $lifecycle['credential'],
                    function (string $targetConnection, Connection $connection) use (
                        $lifecycle,
                        $sourceConnection,
                    ): void {
                        $evidence = $this->verifyCutoverEvidence(
                            $lifecycle,
                            $sourceConnection,
                            $targetConnection,
                            $connection,
                        );
                        $this->assertStoredCutoverEvidence($lifecycle, $evidence);
                    },
                );
            });
            $this->runtimeAccountManager->lockCompletedLegacyCopy(
                $lifecycle['tenant'],
                $lifecycle['attempt'],
                $lifecycle['credential'],
            );
            $this->verifyCompletedLive($lifecycle);
            $this->activateCompleted($lifecycle);
            $this->sourceBarrier->assertHeld();
            $this->runtimeAccountManager->unlockAfterLegacyCopy(
                $lifecycle['tenant'],
                $lifecycle['attempt'],
                $lifecycle['credential'],
            );
        } catch (Throwable $exception) {
            try {
                $this->runtimeAccountManager->lockCompletedLegacyCopy(
                    $lifecycle['tenant'],
                    $lifecycle['attempt'],
                    $lifecycle['credential'],
                );
            } catch (Throwable $relockException) {
                try {
                    Log::critical('Completed legacy copy runtime account could not be re-locked.', [
                        'tenant_id' => (string) $lifecycle['tenant']->getTenantKey(),
                        'attempt_id' => (string) $lifecycle['attempt']->getKey(),
                        'run_generation' => (int) $lifecycle['attempt']->run_generation,
                        'exception_type' => $relockException::class,
                    ]);
                } catch (Throwable) {
                }
            }
            $this->deactivateCompleted($lifecycle);

            throw $exception;
        }
    }

    /**
     * @param array{
     *     tenant: Tenant,
     *     attempt: TenantProvisioningAttempt,
     *     copy: TenantDataCopy,
     *     credential: TenantDatabaseCredential
     * } $lifecycle
     */
    private function deactivateCompleted(array $lifecycle): void
    {
        try {
            DB::connection('central')->transaction(function () use ($lifecycle): void {
                $tenant = Tenant::query()
                    ->whereKey($lifecycle['tenant']->getTenantKey())
                    ->lockForUpdate()
                    ->first();
                $attempt = TenantProvisioningAttempt::query()
                    ->whereKey($lifecycle['attempt']->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($tenant === null
                    || $attempt === null
                    || $attempt->state !== ProvisioningAttemptState::Succeeded
                    || ! hash_equals(
                        (string) $tenant->current_provisioning_attempt_id,
                        (string) $attempt->getKey(),
                    )
                ) {
                    return;
                }

                $tenant->forceFill([
                    'status' => 'inactive',
                    'provisioning_error' => ProvisioningErrorCode::VerificationFailed->safeMessage(),
                    'provisioning_failed_at' => now(),
                ])->save();
            });
        } catch (Throwable) {
            // Runtime account is already locked. Central status repair remains operator-visible.
        }
    }

    /**
     * @return array{snapshot: array{counts: array<string, int>, checksums: array<string, string>}, administrator: array{id: int, password_hash: string}}
     */
    private function readSourceEvidence(string $tenantId): array
    {
        return $this->sourceSnapshot->run(function (string $sourceConnection) use ($tenantId): array {
            $this->preflight->assertGlobalOwnership($sourceConnection);

            return [
                'snapshot' => $this->preflight->inspectSource($tenantId, $sourceConnection),
                'administrator' => $this->administrator->resolve($tenantId, $sourceConnection),
            ];
        });
    }

    private function assertCurrentSource(
        string $attemptId,
        int $runGeneration,
        string $guard,
    ): void {
        $this->sourceSnapshot->run(function (string $sourceConnection) use (
            $attemptId,
            $runGeneration,
            $guard,
        ): void {
            $this->failurePhase = "{$guard}_source_lifecycle";
            $lifecycle = $this->state->current($attemptId, $runGeneration);
            $this->failurePhase = "{$guard}_source_ownership";
            $this->preflight->assertGlobalOwnership($sourceConnection);
            $this->failurePhase = "{$guard}_source_evidence";
            $this->assertSourceEvidence(
                $lifecycle['tenant'],
                $lifecycle['copy'],
                $lifecycle['attempt'],
                $sourceConnection,
            );
        });
    }

    private function assertSourceEvidence(
        Tenant $tenant,
        TenantDataCopy $copy,
        TenantProvisioningAttempt $attempt,
        string $sourceConnection,
    ): void {
        $source = $this->preflight->inspectSource(
            (string) $tenant->getTenantKey(),
            $sourceConnection,
        );
        $administrator = $this->administrator->resolve(
            (string) $tenant->getTenantKey(),
            $sourceConnection,
        );

        if (! $this->mapsAreIdentical($copy->source_counts, $source['counts'])
            || ! $this->mapsAreIdentical($copy->source_checksums, $source['checksums'])
            || (int) $copy->source_admin_user_id !== $administrator['id']
            || ! hash_equals((string) $attempt->admin_password_hash, $administrator['password_hash'])
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::SourceDrift);
        }
    }

    private function assertSnapshotMatchesCopy(TenantDataCopy $copy, array $verification): void
    {
        if (! $this->mapsAreIdentical($copy->source_counts, $verification['source_counts'])
            || ! $this->mapsAreIdentical($copy->source_checksums, $verification['source_checksums'])
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::SourceDrift);
        }
    }

    /**
     * @param array{
     *     tenant: Tenant,
     *     attempt: TenantProvisioningAttempt,
     *     copy: TenantDataCopy,
     *     credential: TenantDatabaseCredential
     * } $lifecycle
     * @return array<string, mixed>
     */
    private function verifyCutoverEvidence(
        array $lifecycle,
        string $sourceConnection,
        string $targetConnection,
        ?Connection $runtimeConnection,
        ?array $migrationEvidence = null,
    ): array {
        $tenant = $lifecycle['tenant'];
        $attempt = $lifecycle['attempt'];
        $copy = $lifecycle['copy'];
        $credential = $lifecycle['credential'];

        $this->preflight->assertGlobalOwnership($sourceConnection);
        $this->assertSourceEvidence($tenant, $copy, $attempt, $sourceConnection);
        $this->preflight->inspectTarget($targetConnection, $sourceConnection);
        $schemaFingerprint = $this->preflight->schemaFingerprint(
            $targetConnection,
            $sourceConnection,
        );
        $marker = $this->ownershipMarker->assertOwnedBy(
            DB::connection('tenant_provisioner'),
            $tenant,
            TenantDatabaseOwnerKind::LegacyCopy,
            (string) $attempt->getKey(),
        );
        $migrations = $migrationEvidence ?? $this->migrationRunner->verify($tenant);
        if ($runtimeConnection === null) {
            $record = $this->cutoverEvidence->recordFor($attempt);
            $runtime = is_array($record?->evidence)
                ? ($record->evidence['runtime'] ?? null)
                : null;
            if (! is_array($runtime)) {
                throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
            }
        } else {
            $runtime = $this->privilegeVerifier->verifyExisting(
                $tenant,
                $credential,
                $runtimeConnection,
                $this->verifiedOtherTenant($tenant),
            );
            unset($runtime['runtime_username']);
            $runtime['account_key_checksum'] = hash(
                'sha256',
                (string) $credential->runtime_account_key,
            );
        }
        $data = $this->verifier->verify(
            (string) $tenant->getTenantKey(),
            $sourceConnection,
            $targetConnection,
            $attempt->state === ProvisioningAttemptState::Running,
            $attempt->state === ProvisioningAttemptState::Running
                ? fn (array $minimums) => $this->migrationRunner->synchronizeAutoIncrement(
                    $tenant,
                    $minimums,
                )
                : null,
        );
        $data['schema_fingerprint'] = $schemaFingerprint;
        $this->assertSnapshotMatchesCopy($copy, $data);

        if (! $this->mapsAreIdentical($copy->target_counts, $data['target_counts'])
            || ! $this->mapsAreIdentical($copy->target_checksums, $data['target_checksums'])
            || ! $tenant->domains()->exists()
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
        }

        $this->verifyCopiedAdministrator($targetConnection, $copy, $attempt);

        return [
            'evidence_version' => 1,
            'workflow' => [
                'tenant_id' => (string) $tenant->getTenantKey(),
                'attempt_id' => (string) $attempt->getKey(),
                'run_generation' => (int) $attempt->run_generation,
                'credential_generation' => (int) $credential->credential_generation,
                'credential_attempt_id' => (string) $credential->issued_for_attempt_id,
                'credential_run_generation' => (int) $credential->issued_for_run_generation,
                'target_database' => MySqlTenantIdentifier::databaseNameFor($tenant),
                'schema_version' => $this->manifest->schemaVersion(),
                'domain_present' => true,
            ],
            'marker' => $marker,
            'migrations' => $migrations,
            'runtime' => $runtime,
            'administrator' => [
                'id' => (int) $copy->source_admin_user_id,
                'password_hash_checksum' => hash(
                    'sha256',
                    (string) $attempt->admin_password_hash,
                ),
            ],
            'data' => $data,
        ];
    }

    /**
     * @param array{
     *     tenant: Tenant,
     *     attempt: TenantProvisioningAttempt,
     *     copy: TenantDataCopy,
     *     credential: TenantDatabaseCredential
     * } $lifecycle
     * @param  array<string, mixed>  $current
     */
    private function assertStoredCutoverEvidence(array $lifecycle, array $current): void
    {
        if (! $this->cutoverEvidence->isAuthenticAndBound(
            $lifecycle['tenant'],
            $lifecycle['attempt'],
            $lifecycle['credential'],
            $lifecycle['copy'],
        )) {
            throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
        }

        $record = $this->cutoverEvidence->recordFor($lifecycle['attempt']);
        if ($record === null) {
            throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
        }

        $stored = $this->normalizedComparableEvidence($record->evidence);
        $live = $this->normalizedComparableEvidence($current);

        if ($stored !== $live) {
            throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
        }
    }

    /** @param array<string, mixed> $evidence */
    private function normalizedComparableEvidence(array $evidence): array
    {
        unset($evidence['runtime']['other_tenant_denied']);
        unset($evidence['data']['auto_increment']['probes']);

        return $this->cutoverEvidence->canonicalize($evidence);
    }

    private function verifyCopiedAdministrator(
        string $targetConnection,
        TenantDataCopy $copy,
        TenantProvisioningAttempt $attempt,
    ): void {
        $administrator = DB::connection($targetConnection)
            ->table('users')
            ->where('id', $copy->source_admin_user_id)
            ->first(['id', 'role', 'is_active', 'password']);

        if ($administrator === null
            || (string) $administrator->role !== 'shop_admin'
            || ! (bool) $administrator->is_active
            || ! hash_equals((string) $attempt->admin_password_hash, (string) $administrator->password)
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
        }
    }

    private function verifiedOtherTenant(Tenant $tenant): ?Tenant
    {
        $candidates = Tenant::query()
            ->whereKeyNot($tenant->getTenantKey())
            ->whereNotNull('provisioned_at')
            ->whereHas('currentProvisioningAttempt', function ($query): void {
                $query
                    ->where('state', ProvisioningAttemptState::Succeeded->value)
                    ->where('stage', ProvisioningStage::Verified->value);
            })
            ->whereHas('runtimeDatabaseCredential')
            ->with(['currentProvisioningAttempt', 'runtimeDatabaseCredential'])
            ->get();

        $this->databaseManager->setConnection('tenant_provisioner');

        foreach ($candidates as $candidate) {
            $attempt = $candidate->currentProvisioningAttempt;
            $credential = $candidate->runtimeDatabaseCredential;

            if (! $attempt instanceof TenantProvisioningAttempt
                || ! $credential instanceof TenantDatabaseCredential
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

    /**
     * @return array{
     *     tenant: Tenant,
     *     attempt: TenantProvisioningAttempt,
     *     copy: TenantDataCopy,
     *     credential: TenantDatabaseCredential
     * }
     */
    private function completedLifecycle(Tenant $tenant): array
    {
        $tenant = $tenant->fresh([
            'currentProvisioningAttempt',
            'dataCopy',
            'runtimeDatabaseCredential',
        ]);
        $attempt = $tenant?->currentProvisioningAttempt;
        $copy = $tenant?->dataCopy;
        $credential = $tenant?->runtimeDatabaseCredential;

        if (! $tenant instanceof Tenant
            || ! $attempt instanceof TenantProvisioningAttempt
            || ! $copy instanceof TenantDataCopy
            || ! $credential instanceof TenantDatabaseCredential
            || $attempt->workflow !== ProvisioningWorkflow::LegacyCopy
            || $attempt->state !== ProvisioningAttemptState::Succeeded
            || $attempt->stage !== ProvisioningStage::Verified
            || $attempt->data_copied_at === null
            || $attempt->verified_at === null
            || $attempt->completed_at === null
            || $copy->status !== 'completed'
            || $copy->verified_at === null
            || $copy->completed_at === null
            || ! hash_equals((string) $attempt->getKey(), (string) $copy->run_uuid)
            || ! hash_equals((string) $attempt->getKey(), (string) $copy->provisioning_attempt_id)
            || ! hash_equals((string) $attempt->getKey(), (string) $credential->issued_for_attempt_id)
            || (int) $credential->issued_for_run_generation !== (int) $attempt->run_generation
            || (int) $attempt->run_generation !== (int) $copy->run_generation
            || (int) $copy->verified_credential_generation !== (int) $credential->credential_generation
            || ! $this->cutoverEvidence->isAuthenticAndBound(
                $tenant,
                $attempt,
                $credential,
                $copy,
            )
            || ! hash_equals(
                MySqlTenantIdentifier::databaseNameFor($tenant),
                (string) $copy->target_database,
            )
            || ! $this->mapsAreIdentical($copy->source_counts, $copy->target_counts)
            || ! $this->mapsAreIdentical($copy->source_checksums, $copy->target_checksums)
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
        }

        return compact('tenant', 'attempt', 'copy', 'credential');
    }

    private function mapsAreIdentical(?array $left, ?array $right): bool
    {
        if ($left === null || $right === null) {
            return false;
        }

        ksort($left, SORT_STRING);
        ksort($right, SORT_STRING);

        return $left === $right;
    }

    private function logFailure(
        string $attemptId,
        int $runGeneration,
        TenantProvisioningException $exception,
    ): void {
        $technical = $exception->getPrevious() ?? $exception;
        $attempt = TenantProvisioningAttempt::query()
            ->select(['tenant_id', 'stage'])
            ->whereKey($attemptId)
            ->first();
        $context = [
            'tenant_id' => $attempt?->tenant_id,
            'attempt_id' => $attemptId,
            'run_generation' => $runGeneration,
            'stage' => $attempt?->stage?->value,
            'failure_phase' => $this->failurePhase,
            'error_code' => $exception->errorCode->value,
            'exception_type' => $technical::class,
        ];

        if ($technical instanceof QueryException) {
            $context['sql_state'] = (string) ($technical->errorInfo[0] ?? '');
            $context['driver_code'] = (int) ($technical->errorInfo[1] ?? 0);
        }

        if (preg_match('/\A(COPY_PREFLIGHT_[A-Z_]+)/D', $technical->getMessage(), $matches) === 1) {
            $context['technical_code'] = $matches[1];
        }

        try {
            Log::error('Legacy tenant copy failed.', $context);
        } catch (Throwable) {
            // Logging must not expose or replace the safe lifecycle error.
        }
    }
}

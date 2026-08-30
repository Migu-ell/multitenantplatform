<?php

declare(strict_types=1);

namespace App\Actions\Tenancy;

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningStage;
use App\Enums\ProvisioningWorkflow;
use App\Models\Tenant;
use App\Models\TenantDatabaseCredential;
use App\Models\TenantDataCopy;
use App\Models\TenantProvisioningAttempt;
use App\Services\Tenancy\CutoverEvidenceAuthenticator;
use App\Services\Tenancy\TenantSchemaDeploymentRecorder;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Contracts\Encryption\DecryptException;
use Throwable;

final class AssessTenantRuntimeReadiness
{
    public function __construct(
        private readonly CutoverEvidenceAuthenticator $cutoverEvidence,
        private readonly TenantSchemaDeploymentRecorder $schemaDeployments,
    ) {}

    public function assess(Tenant $tenant): bool
    {
        if ($tenant->status !== 'active'
            || $tenant->requested_status !== 'active'
        ) {
            return false;
        }

        return $this->canActivate($tenant);
    }

    public function canActivate(Tenant $tenant): bool
    {
        if ($tenant->provisioned_at === null) {
            return false;
        }

        $tenant->loadMissing([
            'currentProvisioningAttempt',
            'runtimeDatabaseCredential',
            'dataCopy',
        ]);

        $attempt = $tenant->currentProvisioningAttempt;
        $credential = $tenant->runtimeDatabaseCredential;

        if (! $attempt instanceof TenantProvisioningAttempt
            || ! $credential instanceof TenantDatabaseCredential
            || $attempt->state !== ProvisioningAttemptState::Succeeded
            || $attempt->stage !== ProvisioningStage::Verified
            || $attempt->error_code !== null
            || $attempt->failed_at !== null
            || $attempt->claimed_at === null
            || $attempt->database_created_at === null
            || $attempt->migrated_at === null
            || $attempt->runtime_granted_at === null
            || $attempt->verified_at === null
            || $attempt->completed_at === null
            || ! hash_equals((string) $attempt->getKey(), (string) $tenant->current_provisioning_attempt_id)
            || ! hash_equals((string) $attempt->getKey(), (string) $credential->issued_for_attempt_id)
            || (int) $credential->issued_for_run_generation !== (int) $attempt->run_generation
            || (int) $credential->credential_generation < 1
        ) {
            return false;
        }

        if (! $this->workflowEvidenceIsReady($tenant, $attempt, $credential)
            || ! $this->schemaDeployments->isCurrent($tenant, $attempt)
        ) {
            return false;
        }

        try {
            $databaseName = MySqlTenantIdentifier::databaseNameFor($tenant);
            $runtimeUsername = (string) $credential->runtime_username;
            $runtimeHost = (string) $credential->runtime_account_host;
            $runtimePassword = (string) $credential->runtime_password;

            MySqlTenantIdentifier::assertDatabaseName((string) $credential->canonical_database_name);
            MySqlTenantIdentifier::assertRuntimeUsername($runtimeUsername);
            TenantDatabaseCredential::assertRuntimeAccountHost($runtimeHost);

            return $runtimePassword !== ''
                && hash_equals($databaseName, (string) $credential->canonical_database_name)
                && hash_equals(
                    TenantDatabaseCredential::runtimeAccountKey(
                        (string) $tenant->getTenantKey(),
                        $runtimeHost,
                    ),
                    (string) $credential->runtime_account_key,
                );
        } catch (DecryptException) {
            return false;
        } catch (Throwable) {
            return false;
        }
    }

    private function workflowEvidenceIsReady(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        TenantDatabaseCredential $credential,
    ): bool {
        if ($attempt->workflow === ProvisioningWorkflow::Provisioning) {
            return $attempt->admin_created_at !== null
                && $attempt->data_copied_at === null;
        }

        if ($attempt->workflow !== ProvisioningWorkflow::LegacyCopy
            || $attempt->admin_created_at !== null
            || $attempt->data_copied_at === null
        ) {
            return false;
        }

        $copy = $tenant->dataCopy;

        return $copy instanceof TenantDataCopy
            && $copy->status === 'completed'
            && $copy->verified_at !== null
            && $copy->completed_at !== null
            && hash_equals((string) $attempt->getKey(), (string) $copy->run_uuid)
            && hash_equals((string) $attempt->getKey(), (string) $copy->provisioning_attempt_id)
            && (int) $attempt->run_generation === (int) $copy->run_generation
            && (int) $credential->credential_generation === (int) $copy->verified_credential_generation
            && $copy->source_counts === $copy->target_counts
            && $copy->source_checksums === $copy->target_checksums
            && $this->cutoverEvidence->isAuthenticAndBound(
                $tenant,
                $attempt,
                $credential,
                $copy,
            )
            && hash_equals(
                MySqlTenantIdentifier::databaseNameFor($tenant),
                (string) $copy->target_database,
            );
    }
}

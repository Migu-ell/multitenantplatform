<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Models\TenantDatabaseCredential;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\MySqlConnectionTarget;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ScopedIssuedTenantConnection
{
    private const CONNECTION = 'tenant_issued_scope';

    public function __construct(
        private readonly MySqlTenantProvisioningLock $provisioningLock,
    ) {}

    public function runForRunning(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        TenantDatabaseCredential $credential,
        callable $callback,
    ): mixed {
        $this->provisioningLock->assertOwned($tenant);
        $this->assertBoundLifecycle(
            $tenant,
            $attempt,
            $credential,
            ProvisioningAttemptState::Running,
        );

        return $this->run($tenant, $credential, $callback);
    }

    public function runForCompleted(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        TenantDatabaseCredential $credential,
        callable $callback,
    ): mixed {
        $this->assertBoundLifecycle(
            $tenant,
            $attempt,
            $credential,
            ProvisioningAttemptState::Succeeded,
        );

        return $this->run($tenant, $credential, $callback);
    }

    private function run(
        Tenant $tenant,
        TenantDatabaseCredential $credential,
        callable $callback,
    ): mixed {
        $original = config('database.connections.'.self::CONNECTION);

        try {
            $template = config('database.connections.tenant_template');
            if (! is_array($template)) {
                throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
            }

            unset($template['url']);
            $database = MySqlTenantIdentifier::databaseNameFor($tenant);
            $template['database'] = $database;
            $template['username'] = (string) $credential->runtime_username;
            $template['password'] = (string) $credential->runtime_password;

            DB::purge(self::CONNECTION);
            config()->set('database.connections.'.self::CONNECTION, $template);
            $connection = DB::connection(self::CONNECTION);
            $connection->disableQueryLog();

            if (! MySqlConnectionTarget::matches($connection, self::CONNECTION, $database)) {
                throw new TenantProvisioningException(ProvisioningErrorCode::VerificationFailed);
            }

            return $callback(self::CONNECTION, $connection);
        } catch (TenantProvisioningException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new TenantProvisioningException(
                ProvisioningErrorCode::VerificationFailed,
                $exception,
            );
        } finally {
            DB::purge(self::CONNECTION);
            config()->set('database.connections.'.self::CONNECTION, $original);
        }
    }

    private function assertBoundLifecycle(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        TenantDatabaseCredential $credential,
        ProvisioningAttemptState $expectedState,
    ): void {
        $currentTenant = Tenant::query()->whereKey($tenant->getTenantKey())->first();
        $currentAttempt = TenantProvisioningAttempt::query()
            ->whereKey($attempt->getKey())
            ->first();
        $currentCredential = TenantDatabaseCredential::query()
            ->whereKey($tenant->getTenantKey())
            ->first();

        if ($currentTenant === null
            || $currentAttempt === null
            || $currentCredential === null
            || $currentAttempt->state !== $expectedState
            || ! hash_equals(
                (string) $currentTenant->current_provisioning_attempt_id,
                (string) $currentAttempt->getKey(),
            )
            || ! hash_equals(
                (string) $currentTenant->getTenantKey(),
                (string) $currentAttempt->tenant_id,
            )
            || ! hash_equals(
                (string) $currentAttempt->getKey(),
                (string) $currentCredential->issued_for_attempt_id,
            )
            || (int) $currentCredential->issued_for_run_generation !== (int) $currentAttempt->run_generation
            || (int) $credential->issued_for_run_generation !== (int) $currentAttempt->run_generation
            || (int) $credential->credential_generation !== (int) $currentCredential->credential_generation
            || ! hash_equals(
                MySqlTenantIdentifier::databaseNameFor($currentTenant),
                (string) $currentCredential->canonical_database_name,
            )
            || (string) $currentCredential->runtime_password === ''
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
        }
    }
}

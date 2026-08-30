<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Enums\TenantDatabaseOwnerKind;
use App\Models\Tenant;
use App\Models\TenantCopyEvidence;
use App\Models\TenantDatabaseCredential;
use App\Models\TenantDataCopy;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class CutoverEvidenceAuthenticator
{
    public function assertConfigured(): void
    {
        $current = $this->currentKey();
        $previous = $this->validatedKeyPair(
            config('tenancy.cutover_evidence.previous_key_id'),
            config('tenancy.cutover_evidence.previous_key'),
            false,
        );
        $retained = config('tenancy.cutover_evidence.retained_keys');
        if (! is_array($retained)) {
            throw new RuntimeException('Cutover evidence retained keyring is invalid.');
        }

        $seen = [$current[0] => true];
        if ($previous !== null) {
            if (isset($seen[$previous[0]])) {
                throw new RuntimeException('Cutover evidence key IDs must be unique.');
            }
            $seen[$previous[0]] = true;
        }

        foreach ($retained as $keyId => $key) {
            $pair = $this->validatedKeyPair($keyId, $key, false);
            if ($pair === null || isset($seen[$pair[0]])) {
                throw new RuntimeException('Cutover evidence key IDs must be unique.');
            }
            $seen[$pair[0]] = true;
        }
    }

    public function isAuthenticAndBound(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        TenantDatabaseCredential $credential,
        TenantDataCopy $copy,
    ): bool {
        try {
            $record = $this->recordFor($attempt);
            if (! $record instanceof TenantCopyEvidence) {
                return false;
            }

            return $this->recordIsAuthenticAndBound(
                $record,
                $tenant,
                $attempt,
                $credential,
                $copy,
            );
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string, mixed> $evidence */
    public function record(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        array $evidence,
    ): TenantCopyEvidence {
        $existing = $this->recordFor($attempt);

        if ($existing instanceof TenantCopyEvidence) {
            if (! hash_equals(
                (string) $existing->digest,
                $this->digest($evidence, (string) $existing->signing_key_id),
            )
                || ! $this->sameCanonical($existing->evidence, $evidence)
            ) {
                throw new RuntimeException('Current cutover evidence conflicts with immutable audit evidence.');
            }

            return $existing;
        }

        [$keyId] = $this->currentKey();
        $digest = $this->digest($evidence, $keyId);
        $record = new TenantCopyEvidence;
        $record->forceFill([
            'id' => (string) Str::uuid(),
            'tenant_id' => (string) $tenant->getTenantKey(),
            'provisioning_attempt_id' => (string) $attempt->getKey(),
            'run_generation' => (int) $attempt->run_generation,
            'credential_generation' => (int) ($evidence['workflow']['credential_generation'] ?? 0),
            'evidence_version' => (int) ($evidence['evidence_version'] ?? 0),
            'schema_fingerprint' => (string) ($evidence['data']['schema_fingerprint'] ?? ''),
            'migration_content_digest' => (string) ($evidence['migrations']['checksum'] ?? ''),
            'signing_key_id' => $keyId,
            'evidence' => $evidence,
            'digest' => $digest,
            'created_at' => now(),
        ]);
        $record->save();

        return $record->fresh();
    }

    public function recordFor(TenantProvisioningAttempt $attempt): ?TenantCopyEvidence
    {
        return TenantCopyEvidence::query()
            ->where('provisioning_attempt_id', $attempt->getKey())
            ->where('run_generation', $attempt->run_generation)
            ->first();
    }

    private function recordIsAuthenticAndBound(
        TenantCopyEvidence $record,
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        TenantDatabaseCredential $credential,
        TenantDataCopy $copy,
    ): bool {
        $evidence = $record->evidence;
        $database = MySqlTenantIdentifier::databaseNameFor($tenant);

        if (! is_array($evidence)
            || ! hash_equals((string) $tenant->getTenantKey(), (string) $record->tenant_id)
            || ! hash_equals((string) $attempt->getKey(), (string) $record->provisioning_attempt_id)
            || (int) $record->run_generation !== (int) $attempt->run_generation
            || (int) $record->credential_generation !== (int) $credential->credential_generation
            || (int) $record->evidence_version !== 1
            || ! hash_equals(
                (string) $record->schema_fingerprint,
                (string) ($evidence['data']['schema_fingerprint'] ?? ''),
            )
            || ! hash_equals(
                (string) $record->migration_content_digest,
                (string) ($evidence['migrations']['checksum'] ?? ''),
            )
            || ! hash_equals((string) $record->getKey(), (string) $copy->cutover_evidence_id)
            || ! is_string($record->digest)
            || mb_strlen($record->digest) !== 64
            || ! hash_equals($record->digest, $this->digest($evidence, (string) $record->signing_key_id))
            || ($evidence['evidence_version'] ?? null) !== 1
            || ($evidence['data']['evidence_version'] ?? null) !== 1
            || ! hash_equals((string) $tenant->getTenantKey(), (string) ($evidence['workflow']['tenant_id'] ?? ''))
            || ! hash_equals((string) $attempt->getKey(), (string) ($evidence['workflow']['attempt_id'] ?? ''))
            || (int) ($evidence['workflow']['run_generation'] ?? 0) !== (int) $attempt->run_generation
            || (int) ($evidence['workflow']['credential_generation'] ?? 0) !== (int) $credential->credential_generation
            || ! hash_equals((string) $attempt->getKey(), (string) ($evidence['workflow']['credential_attempt_id'] ?? ''))
            || (int) ($evidence['workflow']['credential_run_generation'] ?? 0) !== (int) $attempt->run_generation
            || ! hash_equals($database, (string) ($evidence['workflow']['target_database'] ?? ''))
            || ! hash_equals((string) $copy->schema_version, (string) ($evidence['workflow']['schema_version'] ?? ''))
            || preg_match(
                '/\A[a-f0-9]{64}\z/D',
                (string) ($evidence['data']['schema_fingerprint'] ?? ''),
            ) !== 1
            || ($evidence['workflow']['domain_present'] ?? false) !== true
            || ! hash_equals((string) $tenant->getTenantKey(), (string) ($evidence['marker']['tenant_id'] ?? ''))
            || ! hash_equals($database, (string) ($evidence['marker']['database_name'] ?? ''))
            || ! hash_equals(TenantDatabaseOwnerKind::LegacyCopy->value, (string) ($evidence['marker']['owner_type'] ?? ''))
            || ! hash_equals((string) $attempt->getKey(), (string) ($evidence['marker']['owner_token'] ?? ''))
            || ! hash_equals($database, (string) ($evidence['runtime']['selected_database'] ?? ''))
            || ! hash_equals(
                hash('sha256', (string) $credential->runtime_account_key),
                (string) ($evidence['runtime']['account_key_checksum'] ?? ''),
            )
            || ($evidence['runtime']['dml_allowed'] ?? false) !== true
            || ($evidence['runtime']['ddl_denied'] ?? false) !== true
            || ($evidence['runtime']['central_denied'] ?? false) !== true
            || ($evidence['runtime']['exact_dml_grant'] ?? false) !== true
            || (int) ($evidence['administrator']['id'] ?? 0) !== (int) $copy->source_admin_user_id
            || ! hash_equals(
                hash('sha256', (string) $attempt->admin_password_hash),
                (string) ($evidence['administrator']['password_hash_checksum'] ?? ''),
            )
            || preg_match(
                '/\A[a-f0-9]{64}\z/D',
                (string) ($evidence['migrations']['checksum'] ?? ''),
            ) !== 1
            || ! $this->sameCanonical($evidence['data']['source_counts'] ?? null, $copy->source_counts)
            || ! $this->sameCanonical($evidence['data']['target_counts'] ?? null, $copy->target_counts)
            || ! $this->sameCanonical($evidence['data']['source_checksums'] ?? null, $copy->source_checksums)
            || ! $this->sameCanonical($evidence['data']['target_checksums'] ?? null, $copy->target_checksums)
            || ! $this->sameCanonical(
                $evidence['data']['source_decimal_aggregates'] ?? null,
                $evidence['data']['target_decimal_aggregates'] ?? null,
            )
            || ! $this->sameCanonical(
                $evidence['data']['source_password_evidence'] ?? null,
                $evidence['data']['target_password_evidence'] ?? null,
            )
            || ! is_array($evidence['data']['target_foreign_keys'] ?? null)
            || ($evidence['data']['target_foreign_keys'] ?? []) === []
        ) {
            return false;
        }

        foreach (['categories', 'customers'] as $probeTable) {
            $probe = $evidence['data']['auto_increment']['probes'][$probeTable] ?? null;
            if (! is_array($probe)
                || (int) ($probe['pre_probe_next_id'] ?? 0) < 1
                || (int) ($probe['assigned_id'] ?? 0) < (int) $probe['pre_probe_next_id']
                || (int) ($probe['restored_next_id'] ?? 0) !== (int) $probe['pre_probe_next_id']
            ) {
                return false;
            }
        }

        $sourceMinimums = $evidence['data']['auto_increment']['source_minimums'] ?? null;
        $targetAutoIncrement = $evidence['data']['auto_increment']['target'] ?? null;
        if (! is_array($sourceMinimums)
            || $sourceMinimums === []
            || ! is_array($targetAutoIncrement)
            || array_keys($sourceMinimums) !== array_keys($targetAutoIncrement)
        ) {
            return false;
        }

        foreach ($sourceMinimums as $table => $sourceMinimumValue) {
            $sourceMinimum = (int) $sourceMinimumValue;
            $maximum = (int) ($evidence['data']['auto_increment']['target'][$table]['maximum_id'] ?? -1);
            $next = (int) ($evidence['data']['auto_increment']['target'][$table]['next_id'] ?? 0);

            if ($sourceMinimum < 1 || $maximum < 0 || $next <= $maximum || $next < $sourceMinimum) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $evidence */
    public function digest(array $evidence, ?string $keyId = null): string
    {
        [, $key] = $keyId === null ? $this->currentKey() : $this->keyById($keyId);

        return hash_hmac(
            'sha256',
            json_encode($this->canonicalize($evidence), JSON_THROW_ON_ERROR),
            $key,
        );
    }

    /** @return array{string, string} */
    private function currentKey(): array
    {
        return $this->validatedKeyPair(
            config('tenancy.cutover_evidence.current_key_id'),
            config('tenancy.cutover_evidence.current_key'),
        );
    }

    /** @return array{string, string} */
    private function keyById(string $keyId): array
    {
        $current = $this->currentKey();
        if (hash_equals($current[0], $keyId)) {
            return $current;
        }

        $previous = $this->validatedKeyPair(
            config('tenancy.cutover_evidence.previous_key_id'),
            config('tenancy.cutover_evidence.previous_key'),
            false,
        );
        if ($previous !== null && hash_equals($previous[0], $keyId)) {
            return $previous;
        }

        $retained = config('tenancy.cutover_evidence.retained_keys');
        if (! is_array($retained)) {
            throw new RuntimeException('Cutover evidence retained keyring is invalid.');
        }

        if (array_key_exists($current[0], $retained)
            || ($previous !== null && array_key_exists($previous[0], $retained))
        ) {
            throw new RuntimeException('Cutover evidence key IDs must be unique.');
        }

        if (array_key_exists($keyId, $retained)) {
            $pair = $this->validatedKeyPair($keyId, $retained[$keyId], false);
            if ($pair !== null) {
                return $pair;
            }
        }

        throw new RuntimeException('Cutover evidence key is unavailable.');
    }

    /** @return array{string, string}|null */
    private function validatedKeyPair(mixed $keyId, mixed $key, bool $required = true): ?array
    {
        if (! is_string($keyId) || $keyId === '' || ! is_string($key) || $key === '') {
            if (! $required) {
                return null;
            }

            throw new RuntimeException('Cutover evidence key is not configured.');
        }

        $decoded = base64_decode($key, true);
        if (preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/D', $keyId) !== 1
            || ! is_string($decoded)
            || mb_strlen($decoded, '8bit') < 32
        ) {
            throw new RuntimeException('Cutover evidence key configuration is invalid.');
        }

        return [$keyId, $decoded];
    }

    public function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    private function sameCanonical(mixed $left, mixed $right): bool
    {
        return $this->canonicalize($left) === $this->canonicalize($right);
    }
}

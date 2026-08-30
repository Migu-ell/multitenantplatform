<?php

namespace App\Enums;

enum ProvisioningErrorCode: string
{
    case DatabaseLockTimeout = 'database_lock_timeout';
    case DatabaseCreateFailed = 'database_create_failed';
    case DatabaseExistsUnmarked = 'database_exists_unmarked';
    case DatabaseMarkerMismatch = 'database_marker_mismatch';
    case DatabaseMarkerWriteFailed = 'database_marker_write_failed';
    case MigrationFailed = 'migration_failed';
    case RuntimeGrantFailed = 'runtime_grant_failed';
    case AdminUpsertFailed = 'admin_upsert_failed';
    case VerificationFailed = 'verification_failed';
    case DomainCreateFailed = 'domain_create_failed';
    case SourceDrift = 'source_drift';
    case CopyPreflightFailed = 'copy_preflight_failed';
    case CopyFailed = 'copy_failed';
    case WorkflowMismatch = 'workflow_mismatch';
    case AttemptConflict = 'attempt_conflict';
    case UnexpectedFailure = 'unexpected_failure';

    public function safeMessage(): string
    {
        return match ($this) {
            self::DatabaseLockTimeout => 'Tenant database is currently being provisioned by another worker.',
            self::DatabaseCreateFailed => 'Tenant database could not be created.',
            self::DatabaseExistsUnmarked => 'Existing tenant database is not owned by this provisioning workflow.',
            self::DatabaseMarkerMismatch => 'Tenant database ownership marker does not match the current operation.',
            self::DatabaseMarkerWriteFailed => 'Tenant database ownership marker could not be created.',
            self::MigrationFailed => 'Tenant database migrations failed.',
            self::RuntimeGrantFailed => 'Tenant runtime database access could not be granted.',
            self::AdminUpsertFailed => 'Tenant administrator could not be created.',
            self::VerificationFailed => 'Tenant database verification failed.',
            self::DomainCreateFailed => 'Tenant domain could not be created.',
            self::SourceDrift => 'Legacy source data changed after the copy baseline was established.',
            self::CopyPreflightFailed => 'Legacy tenant data did not pass copy preflight checks.',
            self::CopyFailed => 'Legacy tenant data could not be copied.',
            self::WorkflowMismatch => 'Tenant operation does not match the current workflow.',
            self::AttemptConflict => 'Tenant provisioning attempt is no longer current.',
            self::UnexpectedFailure => 'Tenant provisioning failed unexpectedly.',
        };
    }
}

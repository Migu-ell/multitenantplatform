<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::connection('central')->statement(
            "ALTER TABLE `tenant_provisioning_attempts`
             MODIFY `stage` ENUM(
                'pending',
                'claimed',
                'database_created',
                'migrated',
                'runtime_granted',
                'admin_created',
                'data_copied',
                'verified'
             ) NOT NULL DEFAULT 'pending',
             MODIFY `error_code` ENUM(
                'database_lock_timeout',
                'database_create_failed',
                'database_exists_unmarked',
                'database_marker_mismatch',
                'database_marker_write_failed',
                'migration_failed',
                'runtime_grant_failed',
                'admin_upsert_failed',
                'verification_failed',
                'domain_create_failed',
                'source_drift',
                'copy_preflight_failed',
                'copy_failed',
                'workflow_mismatch',
                'attempt_conflict',
                'unexpected_failure'
             ) NULL",
        );

        Schema::connection('central')->table('tenant_provisioning_attempts', function (Blueprint $table): void {
            $table->timestamp('data_copied_at')->nullable()->after('admin_created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection('central')->table('tenant_provisioning_attempts')
            ->where(function ($query): void {
                $query->where('stage', 'data_copied')
                    ->orWhere('workflow', 'legacy_copy');
            })
            ->exists()
        ) {
            throw new RuntimeException('Legacy copy checkpoints must be removed before rollback.');
        }

        Schema::connection('central')->table('tenant_provisioning_attempts', function (Blueprint $table): void {
            $table->dropColumn('data_copied_at');
        });

        DB::connection('central')->statement(
            "ALTER TABLE `tenant_provisioning_attempts`
             MODIFY `stage` ENUM(
                'pending',
                'claimed',
                'database_created',
                'migrated',
                'runtime_granted',
                'admin_created',
                'verified'
             ) NOT NULL DEFAULT 'pending',
             MODIFY `error_code` ENUM(
                'database_lock_timeout',
                'database_create_failed',
                'database_exists_unmarked',
                'database_marker_mismatch',
                'database_marker_write_failed',
                'migration_failed',
                'runtime_grant_failed',
                'admin_upsert_failed',
                'verification_failed',
                'domain_create_failed',
                'attempt_conflict',
                'unexpected_failure'
             ) NULL",
        );
    }
};

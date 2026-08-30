<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->create('tenant_provisioning_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id');
            $table->unsignedInteger('attempt_number');
            $table->unsignedInteger('run_generation')->default(1);
            $table->unsignedInteger('execution_count')->default(0);
            $table->enum('state', ['pending', 'running', 'succeeded', 'failed'])->default('pending');
            $table->enum('stage', [
                'pending',
                'claimed',
                'database_created',
                'migrated',
                'runtime_granted',
                'admin_created',
                'verified',
            ])->default('pending');
            $table->enum('desired_status', ['active', 'inactive']);
            $table->text('admin_password_hash');
            $table->enum('error_code', [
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
                'unexpected_failure',
            ])->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('database_created_at')->nullable();
            $table->timestamp('migrated_at')->nullable();
            $table->timestamp('runtime_granted_at')->nullable();
            $table->timestamp('admin_created_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'attempt_number']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'state']);
            $table->foreign('tenant_id')
                ->references('id')
                ->on('tenants')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('tenant_provisioning_attempts');
    }
};

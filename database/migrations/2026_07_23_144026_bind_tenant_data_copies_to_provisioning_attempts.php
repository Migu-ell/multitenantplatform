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
        if (DB::connection('central')->table('tenant_data_copies')->exists()) {
            throw new RuntimeException(
                'Existing tenant copy checkpoints must be reconciled before lifecycle binding.',
            );
        }

        Schema::connection('central')->table('tenant_data_copies', function (Blueprint $table): void {
            $table->uuid('provisioning_attempt_id')->after('run_uuid');
            $table->unsignedInteger('run_generation')->default(1)->after('provisioning_attempt_id');
            $table->unsignedBigInteger('source_admin_user_id')->after('schema_version');
            $table->boolean('target_reset_required')->default(false)->after('attempt');

            $table->unique('run_uuid', 'tenant_copies_run_uuid_unique');
            $table->foreign(
                ['tenant_id', 'provisioning_attempt_id'],
                'tenant_copies_attempt_foreign',
            )
                ->references(['tenant_id', 'id'])
                ->on('tenant_provisioning_attempts')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection('central')->table('tenant_data_copies')->exists()) {
            throw new RuntimeException('Tenant copy audit records must be retained during rollback.');
        }

        Schema::connection('central')->table('tenant_data_copies', function (Blueprint $table): void {
            $table->dropForeign('tenant_copies_attempt_foreign');
            $table->dropUnique('tenant_copies_run_uuid_unique');
            $table->dropColumn([
                'provisioning_attempt_id',
                'run_generation',
                'source_admin_user_id',
                'target_reset_required',
            ]);
        });
    }
};

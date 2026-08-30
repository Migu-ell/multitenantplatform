<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->table('tenants', function (Blueprint $table): void {
            $table->uuid('current_provisioning_attempt_id')->nullable()->after('requested_status')->index();
            $table->foreign(
                ['id', 'current_provisioning_attempt_id'],
                'tenants_current_provisioning_attempt_owner_foreign',
            )
                ->references(['tenant_id', 'id'])
                ->on('tenant_provisioning_attempts')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('central')->table('tenants', function (Blueprint $table): void {
            $table->dropForeign('tenants_current_provisioning_attempt_owner_foreign');
            $table->dropColumn('current_provisioning_attempt_id');
        });
    }
};

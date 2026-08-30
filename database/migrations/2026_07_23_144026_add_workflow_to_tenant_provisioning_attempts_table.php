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
        Schema::connection('central')->table('tenant_provisioning_attempts', function (Blueprint $table): void {
            $table->enum('workflow', ['provisioning', 'legacy_copy'])
                ->default('provisioning')
                ->after('execution_count')
                ->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection('central')->table('tenant_provisioning_attempts')
            ->where('workflow', 'legacy_copy')
            ->exists()
        ) {
            throw new RuntimeException('Legacy copy attempts must be retained during rollback.');
        }

        Schema::connection('central')->table('tenant_provisioning_attempts', function (Blueprint $table): void {
            $table->dropColumn('workflow');
        });
    }
};

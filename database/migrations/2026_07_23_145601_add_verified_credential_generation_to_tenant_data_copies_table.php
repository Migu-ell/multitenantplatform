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
        Schema::connection('central')->table('tenant_data_copies', function (Blueprint $table): void {
            $table->unsignedInteger('verified_credential_generation')
                ->nullable()
                ->after('source_admin_user_id');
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
            $table->dropColumn('verified_credential_generation');
        });
    }
};

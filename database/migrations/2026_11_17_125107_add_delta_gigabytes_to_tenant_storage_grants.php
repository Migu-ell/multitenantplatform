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
        Schema::connection('central')->table('tenant_storage_grants', function (Blueprint $table): void {
            $table->integer('delta_gigabytes')->default(1);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection('central')->table('tenant_storage_grants')->where('delta_gigabytes', '!=', 1)->exists()) {
            throw new RuntimeException('Storage corrections cannot be represented by the earlier one-GB grant schema.');
        }

        Schema::connection('central')->table('tenant_storage_grants', function (Blueprint $table): void {
            $table->dropColumn('delta_gigabytes');
        });
    }
};

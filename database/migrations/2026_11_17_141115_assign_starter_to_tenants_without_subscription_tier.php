<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::connection('central')->table('tenants')->whereNull('subscription_tier')
            ->update(['subscription_tier' => 'starter']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Assigned plans remain assigned when application code is rolled back.
    }
};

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
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('can_create_products')->default(false);
            $table->boolean('can_manage_pricing')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('users')->where('can_create_products', true)->orWhere('can_manage_pricing', true)->exists()) {
            throw new RuntimeException('Revoke delegated product permissions before rolling back this migration.');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['can_create_products', 'can_manage_pricing']);
        });
    }
};

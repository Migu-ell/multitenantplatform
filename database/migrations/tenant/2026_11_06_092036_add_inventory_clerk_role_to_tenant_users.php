<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->enum('role', ['shop_admin', 'cashier', 'technician', 'inventory_clerk'])->default('cashier')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::getConnection()->table('users')->where('role', 'inventory_clerk')->exists()) {
            throw new RuntimeException('Cannot remove the inventory clerk role while clerk accounts exist.');
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->enum('role', ['shop_admin', 'cashier', 'technician'])->default('cashier')->change();
        });
    }
};

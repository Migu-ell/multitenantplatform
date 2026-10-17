<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->enum('payment_method', ['cash', 'gcash', 'card'])->nullable()->default('cash')->change();
            $table->foreignId('historical_sale_id')->nullable()->unique()
                ->constrained('historical_sales')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::getConnection()->table('sales')->whereNotNull('historical_sale_id')->exists()) {
            throw new RuntimeException('Imported sale summaries must be retained.');
        }

        Schema::table('sales', function (Blueprint $table): void {
            $table->dropUnique(['historical_sale_id']);
            $table->dropConstrainedForeignId('historical_sale_id');
            $table->enum('payment_method', ['cash', 'gcash', 'card'])->default('cash')->change();
        });
    }
};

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
        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedInteger('warranty_days')->default(0);
        });
        Schema::table('sales', function (Blueprint $table): void {
            $table->string('purchaser_name')->nullable()->index();
        });
        Schema::table('sale_items', function (Blueprint $table): void {
            $table->unsignedInteger('warranty_days')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sale_items', fn (Blueprint $table) => $table->dropColumn('warranty_days'));
        Schema::table('sales', function (Blueprint $table): void {
            $table->dropIndex(['purchaser_name']);
            $table->dropColumn('purchaser_name');
        });
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('warranty_days'));
    }
};

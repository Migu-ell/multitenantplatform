<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table): void {
            $table->unsignedSmallInteger('tax_basis_points')->default(1200);
            $table->decimal('vat_amount', 10, 2)->default(0);
            $table->string('customer_name')->nullable();
        });
        Schema::table('quotation_items', function (Blueprint $table): void {
            $table->string('identity_version', 67)->nullable();
            $table->boolean('tracks_stock')->default(true);
        });
        Schema::table('sales', fn (Blueprint $table) => $table->decimal('labor_amount', 10, 2)->default(0));
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('labor_amount'));
        Schema::table('quotation_items', fn (Blueprint $table) => $table->dropColumn(['identity_version', 'tracks_stock']));
        Schema::table('quotations', fn (Blueprint $table) => $table->dropColumn(['tax_basis_points', 'vat_amount', 'customer_name']));
    }
};

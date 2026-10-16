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
        Schema::table('rma_claims', function (Blueprint $table) {
            $table->string('manufacturer_status')->default('not_sent')->index();
            $table->string('manufacturer_name')->nullable();
            $table->string('manufacturer_reference')->nullable();
            $table->text('manufacturer_notes')->nullable();
            $table->timestamp('manufacturer_sent_at')->nullable();
            $table->timestamp('manufacturer_decided_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('rma_claims', function (Blueprint $table) {
            $table->dropIndex(['manufacturer_status']);
            $table->dropColumn([
                'manufacturer_status', 'manufacturer_name', 'manufacturer_reference',
                'manufacturer_notes', 'manufacturer_sent_at', 'manufacturer_decided_at',
            ]);
        });
    }
};

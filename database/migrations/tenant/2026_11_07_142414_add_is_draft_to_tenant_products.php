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
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_draft')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('products')->where('is_draft', true)->exists()) {
            throw new RuntimeException('Resolve existing product drafts before rolling back this migration.');
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('is_draft');
        });
    }
};

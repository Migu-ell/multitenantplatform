<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_logs', function (Blueprint $table): void {
            $table->foreignUuid('inventory_import_batch_id')
                ->nullable()
                ->after('action_by')
                ->constrained('inventory_import_batches')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_logs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('inventory_import_batch_id');
        });
    }
};

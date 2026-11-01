<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();
        if (Schema::hasTable('repair_items') && $connection->table('repair_items')->exists()) {
            throw new RuntimeException('Cannot retire repair items while records exist.');
        }

        if ($connection->table('information_schema.KEY_COLUMN_USAGE')
            ->where('REFERENCED_TABLE_SCHEMA', $connection->getDatabaseName())
            ->where('REFERENCED_TABLE_NAME', 'repair_items')
            ->where(function ($query) use ($connection): void {
                $query->where('TABLE_SCHEMA', '<>', $connection->getDatabaseName())
                    ->orWhere('TABLE_NAME', '<>', 'repair_items');
            })->exists()
        ) {
            throw new RuntimeException('Cannot retire repair items with external foreign key dependencies.');
        }

        Schema::dropIfExists('repair_items');
    }

    public function down(): void
    {
        if (Schema::hasTable('repair_items')) {
            throw new RuntimeException('Cannot restore repair items over an existing table.');
        }

        Schema::create('repair_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('repair_job_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('custom_item_name')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 10, 2)->default(0);
            $table->decimal('line_total', 10, 2)->default(0);
            $table->timestamps();
        });
    }
};

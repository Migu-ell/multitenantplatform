<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();
        if (Schema::hasTable('legacy_product_mappings') && $connection->table('legacy_product_mappings')->exists()) {
            throw new RuntimeException('Cannot retire legacy product mappings while records exist.');
        }

        if ($connection->table('information_schema.KEY_COLUMN_USAGE')
            ->where('REFERENCED_TABLE_SCHEMA', $connection->getDatabaseName())
            ->where('REFERENCED_TABLE_NAME', 'legacy_product_mappings')
            ->where(function ($query) use ($connection): void {
                $query->where('TABLE_SCHEMA', '<>', $connection->getDatabaseName())
                    ->orWhere('TABLE_NAME', '<>', 'legacy_product_mappings');
            })->exists()
        ) {
            throw new RuntimeException('Cannot retire legacy product mappings with external foreign key dependencies.');
        }

        Schema::dropIfExists('legacy_product_mappings');
    }

    public function down(): void
    {
        if (Schema::hasTable('legacy_product_mappings')) {
            throw new RuntimeException('Cannot restore legacy product mappings over an existing table.');
        }

        Schema::create('legacy_product_mappings', function (Blueprint $table): void {
            $table->id();
            $table->string('source_system', 64);
            $table->string('source_product_id', 191);
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('source_sku', 191);
            $table->timestamps();
            $table->unique(['source_system', 'source_product_id'], 'legacy_product_identity_unique');
        });
    }
};

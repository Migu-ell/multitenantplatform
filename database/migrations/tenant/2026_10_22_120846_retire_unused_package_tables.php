<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tables = ['package_items', 'packages'];
        $connection = Schema::getConnection();

        foreach ($tables as $table) {
            if (Schema::hasTable($table) && $connection->table($table)->exists()) {
                throw new RuntimeException('Cannot retire package tables while package records exist.');
            }
        }

        if ($connection->table('information_schema.KEY_COLUMN_USAGE')
            ->where('REFERENCED_TABLE_SCHEMA', $connection->getDatabaseName())
            ->whereIn('REFERENCED_TABLE_NAME', $tables)
            ->where(function ($query) use ($connection, $tables): void {
                $query->where('TABLE_SCHEMA', '<>', $connection->getDatabaseName())
                    ->orWhereNotIn('TABLE_NAME', $tables);
            })
            ->exists()
        ) {
            throw new RuntimeException('Cannot retire package tables with external foreign key dependencies.');
        }

        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('packages') || Schema::hasTable('package_items')) {
            throw new RuntimeException('Cannot restore package tables over an existing table.');
        }

        Schema::create('packages', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name');
            $table->decimal('price', 10, 2)->default(0);
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('package_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 8, 2)->default(1);
            $table->decimal('unit_price', 10, 2)->default(0);
            $table->decimal('line_total', 10, 2)->default(0);
            $table->timestamps();
        });
    }
};

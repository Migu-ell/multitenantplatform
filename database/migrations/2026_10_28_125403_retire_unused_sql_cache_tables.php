<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'central';

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        $connection = $schema->getConnection();
        foreach (['cache', 'cache_locks'] as $table) {
            if ($schema->hasTable($table) && $connection->table($table)->exists()) {
                throw new RuntimeException('Cannot retire SQL cache tables while records exist.');
            }

            if ($connection->table('information_schema.KEY_COLUMN_USAGE')
                ->where('REFERENCED_TABLE_SCHEMA', $connection->getDatabaseName())
                ->where('REFERENCED_TABLE_NAME', $table)
                ->where(function ($query) use ($connection, $table): void {
                    $query->where('TABLE_SCHEMA', '<>', $connection->getDatabaseName())
                        ->orWhere('TABLE_NAME', '<>', $table);
                })->exists()
            ) {
                throw new RuntimeException('Cannot retire SQL cache tables with external foreign key dependencies.');
            }
        }

        $schema->dropIfExists('cache_locks');
        $schema->dropIfExists('cache');
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        if ($schema->hasTable('cache') || $schema->hasTable('cache_locks')) {
            throw new RuntimeException('Cannot restore SQL cache tables over existing tables.');
        }

        $schema->create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });
        $schema->create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });
    }
};

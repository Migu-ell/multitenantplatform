<?php

use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = $this->tenantSchema();
        $tables = ['historical_sales', 'historical_sale_items'];
        $present = array_filter($tables, fn (string $table): bool => $schema->hasTable($table));
        if ($present === []) {
            return;
        }
        if (count($present) !== count($tables)) {
            throw new RuntimeException('Cannot retire a partial historical archive schema.');
        }
        $connection = $schema->getConnection();
        foreach ($tables as $table) {
            if ($connection->table($table)->exists()) {
                throw new RuntimeException('Cannot retire historical archives while records exist.');
            }
        }
        if ($connection->table('information_schema.KEY_COLUMN_USAGE')
            ->where('REFERENCED_TABLE_SCHEMA', $connection->getDatabaseName())
            ->whereIn('REFERENCED_TABLE_NAME', $tables)
            ->where(function ($query) use ($connection, $tables): void {
                $query->where('TABLE_SCHEMA', '<>', $connection->getDatabaseName())
                    ->orWhereNotIn('TABLE_NAME', $tables);
            })->exists()) {
            throw new RuntimeException('Cannot retire historical archives with external foreign key dependencies.');
        }
        if ($connection->table('information_schema.VIEW_TABLE_USAGE')
            ->where('TABLE_SCHEMA', $connection->getDatabaseName())->whereIn('TABLE_NAME', $tables)->exists()
            || $connection->table('information_schema.TRIGGERS')
                ->where('EVENT_OBJECT_SCHEMA', $connection->getDatabaseName())->whereIn('EVENT_OBJECT_TABLE', $tables)->exists()) {
            throw new RuntimeException('Cannot retire historical archives with dependent views or triggers.');
        }

        $schema->drop('historical_sale_items');
        $schema->drop('historical_sales');
    }

    public function down(): void
    {
        $schema = $this->tenantSchema();
        if ($schema->hasTable('historical_sales') || $schema->hasTable('historical_sale_items')) {
            throw new RuntimeException('Cannot restore historical archives over existing tables.');
        }
        $schema->create('historical_sales', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('historical_import_batches');
            $table->string('source_system', 64);
            $table->string('source_sale_id', 191);
            $table->char('payload_sha256', 64);
            $table->timestamp('sold_at')->index();
            $table->string('source_timestamp', 64);
            $table->char('currency', 3);
            $table->decimal('total', 18, 4)->nullable();
            $table->json('financials')->nullable();
            $table->timestamps();
            $table->unique(['source_system', 'source_sale_id'], 'historical_sale_identity_unique');
        });
        $schema->create('historical_sale_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('historical_sale_id')->constrained('historical_sales');
            $table->string('source_system', 64);
            $table->string('source_line_id', 191);
            $table->string('source_product_id', 191)->nullable();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('sku', 191)->nullable();
            $table->string('name');
            $table->decimal('quantity', 18, 4);
            $table->string('uom', 64)->nullable();
            $table->decimal('unit_price', 18, 4)->nullable();
            $table->decimal('price', 18, 4)->nullable();
            $table->decimal('line_total', 18, 4)->nullable();
            $table->string('mapping_status', 32);
            $table->string('eligibility_reason', 32)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['source_system', 'source_line_id'], 'historical_line_identity_unique');
            $table->index(['product_id', 'historical_sale_id']);
        });
    }

    private function tenantSchema(): Builder
    {
        $schema = Schema::connection(null);
        $connection = $schema->getConnection();
        $database = $connection->getDatabaseName();
        $message = 'Tenant archive retirement requires a verified tenant migration connection.';
        if ($connection->getName() !== 'tenant_migration' || $connection->getDriverName() !== 'mysql'
            || $database === DB::connection('central')->getDatabaseName()) {
            throw new RuntimeException($message);
        }
        try {
            MySqlTenantIdentifier::assertDatabaseName($database);
        } catch (DomainException $exception) {
            throw new RuntimeException($message, previous: $exception);
        }
        if (! $schema->hasTable('tenant_database_metadata')) {
            throw new RuntimeException($message);
        }
        $marker = $connection->table('tenant_database_metadata')->where('singleton_id', 1)->first();
        if ($marker === null || $marker->database_name !== $database
            || config('tenancy.database.prefix').$marker->tenant_id !== $database) {
            throw new RuntimeException($message);
        }

        return $schema;
    }
};

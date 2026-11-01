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
        $connection = $schema->getConnection();
        if (! $schema->hasTable('password_reset_tokens')) {
            return;
        }
        if ($connection->table('password_reset_tokens')->exists()) {
            throw new RuntimeException('Cannot retire tenant password reset tokens while records exist.');
        }
        if ($connection->table('information_schema.KEY_COLUMN_USAGE')
            ->where('REFERENCED_TABLE_SCHEMA', $connection->getDatabaseName())
            ->where('REFERENCED_TABLE_NAME', 'password_reset_tokens')
            ->where(function ($query) use ($connection): void {
                $query->where('TABLE_SCHEMA', '<>', $connection->getDatabaseName())
                    ->orWhere('TABLE_NAME', '<>', 'password_reset_tokens');
            })->exists()
        ) {
            throw new RuntimeException('Cannot retire tenant password reset tokens with external foreign key dependencies.');
        }

        $schema->drop('password_reset_tokens');
    }

    public function down(): void
    {
        $schema = $this->tenantSchema();
        if ($schema->hasTable('password_reset_tokens')) {
            throw new RuntimeException('Cannot restore tenant password reset tokens over an existing table.');
        }

        $schema->create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    private function tenantSchema(): Builder
    {
        $schema = Schema::connection(null);
        $connection = $schema->getConnection();
        $database = $connection->getDatabaseName();
        $message = 'Tenant token retirement requires a verified tenant migration connection.';
        if ($connection->getName() !== 'tenant_migration'
            || $connection->getDriverName() !== 'mysql'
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

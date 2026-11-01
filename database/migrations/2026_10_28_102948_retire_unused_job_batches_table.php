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
        if (! $schema->hasTable('job_batches')) {
            return;
        }

        if ($connection->table('job_batches')->exists()) {
            throw new RuntimeException('Cannot retire job batches while records exist.');
        }

        if ($connection->table('information_schema.KEY_COLUMN_USAGE')
            ->where('REFERENCED_TABLE_SCHEMA', $connection->getDatabaseName())
            ->where('REFERENCED_TABLE_NAME', 'job_batches')
            ->where(function ($query) use ($connection): void {
                $query->where('TABLE_SCHEMA', '<>', $connection->getDatabaseName())
                    ->orWhere('TABLE_NAME', '<>', 'job_batches');
            })->exists()
        ) {
            throw new RuntimeException('Cannot retire job batches with external foreign key dependencies.');
        }

        $schema->drop('job_batches');
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        if ($schema->hasTable('job_batches')) {
            throw new RuntimeException('Cannot restore job batches over an existing table.');
        }

        $schema->create('job_batches', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });
    }
};

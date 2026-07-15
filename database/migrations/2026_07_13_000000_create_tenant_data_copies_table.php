<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->create('tenant_data_copies', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->unique();
            $table->uuid('run_uuid');
            $table->string('target_database');
            $table->string('schema_version', 64);
            $table->enum('status', ['pending', 'running', 'failed', 'verified', 'completed'])->default('pending')->index();
            $table->unsignedInteger('attempt')->default(1);
            $table->string('current_table')->nullable();
            $table->unsignedBigInteger('last_source_id')->nullable();
            $table->json('progress')->nullable();
            $table->json('source_counts')->nullable();
            $table->json('target_counts')->nullable();
            $table->json('source_checksums')->nullable();
            $table->json('target_checksums')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('tenant_data_copies');
    }
};

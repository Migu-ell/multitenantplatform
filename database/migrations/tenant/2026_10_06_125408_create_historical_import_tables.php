<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('historical_import_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('format', 32);
            $table->string('source_system', 64);
            $table->string('timezone', 64);
            $table->string('status', 24)->default('uploaded')->index();
            $table->boolean('include_inventory')->default(false);
            $table->char('source_sha256', 64);
            $table->string('source_path', 255)->nullable();
            $table->char('staged_sha256', 64)->nullable();
            $table->string('staged_path', 255)->nullable();
            $table->string('original_filename')->nullable();
            $table->string('worksheet', 128)->nullable();
            $table->json('mapping')->nullable();
            $table->json('preview')->nullable();
            $table->unsignedInteger('source_rows')->default(0);
            $table->unsignedInteger('record_count')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('version')->default(0);
            $table->string('safe_failure_code', 64)->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('confirmed_at')->nullable();
            $table->uuid('confirmation_token')->nullable();
            $table->uuid('dispatch_token')->nullable();
            $table->timestamp('dispatch_lease_expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('historical_import_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('historical_import_batches');
            $table->string('kind', 16);
            $table->string('source_system', 64);
            $table->string('source_id', 191);
            $table->char('payload_sha256', 64);
            $table->unsignedBigInteger('target_id');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['kind', 'source_system', 'source_id'], 'history_source_identity_unique');
            $table->index(['kind', 'target_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('historical_import_records');
        Schema::dropIfExists('historical_import_batches');
    }
};

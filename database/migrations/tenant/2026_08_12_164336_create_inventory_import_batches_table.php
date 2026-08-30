<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_import_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('adapter', 64);
            $table->string('adapter_version', 32);
            $table->string('status', 32)->default('uploaded')->index();
            $table->char('source_sha256', 64);
            $table->char('idempotency_fingerprint', 64)->unique();
            $table->string('source_disk', 64);
            $table->string('source_path', 1024);
            $table->string('original_filename');
            $table->string('sheet_name', 128)->nullable();
            $table->string('delimiter', 8)->nullable();
            $table->json('mapping')->nullable();
            $table->string('duplicate_strategy', 32)->default('fail');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('invalid_rows')->default(0);
            $table->unsignedInteger('created_rows')->default(0);
            $table->unsignedInteger('updated_rows')->default(0);
            $table->unsignedInteger('skipped_rows')->default(0);
            $table->string('report_disk', 64)->nullable();
            $table->string('report_path', 1024)->nullable();
            $table->string('safe_failure_code', 64)->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_import_batches');
    }
};

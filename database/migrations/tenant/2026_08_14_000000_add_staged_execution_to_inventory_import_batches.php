<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_import_batches', function (Blueprint $table): void {
            $table->char('staged_sha256', 64)->nullable()->after('source_path');
            $table->string('staged_disk', 64)->nullable()->after('staged_sha256');
            $table->string('staged_path', 1024)->nullable()->after('staged_disk');
            $table->json('report_metadata')->nullable()->after('report_path');
            $table->timestamp('validated_at')->nullable()->after('safe_failure_code');
            $table->timestamp('import_started_at')->nullable()->after('validated_at');
            $table->timestamp('completed_at')->nullable()->after('import_started_at');
            $table->timestamp('failed_at')->nullable()->after('completed_at');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_import_batches', function (Blueprint $table): void {
            $table->dropColumn([
                'staged_sha256',
                'staged_disk',
                'staged_path',
                'report_metadata',
                'validated_at',
                'import_started_at',
                'completed_at',
                'failed_at',
            ]);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_import_batches', function (Blueprint $table): void {
            $table->unsignedInteger('version')->default(0)->after('status');
            $table->char('mapping_fingerprint', 64)->nullable()->after('mapping');
            $table->json('inspection_metadata')->nullable()->after('mapping_fingerprint');
            $table->unsignedInteger('existing_sku_count')->default(0)->after('invalid_rows');
            $table->unsignedInteger('new_row_count')->default(0)->after('existing_sku_count');
            $table->timestamp('validation_lease_expires_at')->nullable()->after('validated_at');
            $table->timestamp('confirmed_at')->nullable()->after('validation_lease_expires_at');
            $table->uuid('confirmation_token')->nullable()->after('confirmed_at');
            $table->timestamp('queue_dispatched_at')->nullable()->after('queued_at');
            $table->index(['status', 'expires_at'], 'inventory_import_status_expiry_index');
            $table->index('confirmation_token', 'inventory_import_confirmation_token_index');
        });

        Schema::table('inventory_import_batches', function (Blueprint $table): void {
            $table->string('source_disk', 64)->nullable()->change();
            $table->string('source_path', 1024)->nullable()->change();
            $table->string('original_filename')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_import_batches')
            ->whereNull('source_disk')
            ->orWhereNull('source_path')
            ->orWhereNull('original_filename')
            ->exists()
        ) {
            throw new RuntimeException('Cannot restore required import source paths after retained files were purged.');
        }

        Schema::table('inventory_import_batches', function (Blueprint $table): void {
            $table->string('source_disk', 64)->nullable(false)->change();
            $table->string('source_path', 1024)->nullable(false)->change();
            $table->string('original_filename')->nullable(false)->change();
        });

        Schema::table('inventory_import_batches', function (Blueprint $table): void {
            $table->dropIndex('inventory_import_status_expiry_index');
            $table->dropIndex('inventory_import_confirmation_token_index');
            $table->dropColumn([
                'version',
                'mapping_fingerprint',
                'inspection_metadata',
                'existing_sku_count',
                'new_row_count',
                'validation_lease_expires_at',
                'confirmed_at',
                'confirmation_token',
                'queue_dispatched_at',
            ]);
        });
    }
};

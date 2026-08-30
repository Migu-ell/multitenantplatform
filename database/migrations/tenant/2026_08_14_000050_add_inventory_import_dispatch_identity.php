<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_import_batches', function (Blueprint $table): void {
            $table->uuid('dispatch_token')->nullable()->after('confirmation_token');
            $table->unsignedInteger('attempt_version')->nullable()->after('dispatch_token');
            $table->string('dispatch_state', 24)->nullable()->after('attempt_version');
            $table->unsignedInteger('dispatch_attempts')->default(0)->after('dispatch_state');
            $table->timestamp('dispatch_last_attempt_at')->nullable()->after('dispatch_attempts');
            $table->timestamp('dispatch_lease_expires_at')->nullable()->after('dispatch_last_attempt_at');
            $table->timestamp('worker_acknowledged_at')->nullable()->after('dispatch_lease_expires_at');
            $table->unique('dispatch_token', 'inventory_import_dispatch_token_index');
            $table->index(
                ['status', 'dispatch_state', 'dispatch_lease_expires_at'],
                'inventory_import_dispatch_recovery_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('inventory_import_batches', function (Blueprint $table): void {
            $table->dropIndex('inventory_import_dispatch_token_index');
            $table->dropIndex('inventory_import_dispatch_recovery_index');
            $table->dropColumn([
                'dispatch_token',
                'attempt_version',
                'dispatch_state',
                'dispatch_attempts',
                'dispatch_last_attempt_at',
                'dispatch_lease_expires_at',
                'worker_acknowledged_at',
            ]);
        });
    }
};

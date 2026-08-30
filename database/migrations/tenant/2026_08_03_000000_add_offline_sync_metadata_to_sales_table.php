<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->uuid('client_operation_id')->nullable();
            $table->char('client_payload_hash', 64)->nullable();
            $table->unique('client_operation_id');
        });
    }

    public function down(): void
    {
        if (Schema::getConnection()
            ->table('sales')
            ->whereNotNull('client_operation_id')
            ->exists()
        ) {
            throw new RuntimeException(
                'Cannot roll back offline sale idempotency metadata while synchronized offline sales exist.',
            );
        }

        Schema::table('sales', function (Blueprint $table): void {
            $table->dropUnique(['client_operation_id']);
            $table->dropColumn(['client_operation_id', 'client_payload_hash']);
        });
    }
};

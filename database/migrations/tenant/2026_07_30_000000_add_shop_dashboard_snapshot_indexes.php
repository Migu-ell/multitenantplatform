<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->index('created_at', 'sales_created_at_index');
        });

        Schema::table('repair_jobs', function (Blueprint $table): void {
            $table->index('status', 'repair_jobs_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('repair_jobs', function (Blueprint $table): void {
            $table->dropIndex('repair_jobs_status_index');
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->dropIndex('sales_created_at_index');
        });
    }
};

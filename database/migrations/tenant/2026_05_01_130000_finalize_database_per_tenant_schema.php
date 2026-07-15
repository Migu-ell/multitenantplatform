<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $tenantOwnedTables = [
        'categories',
        'customers',
        'products',
        'quotations',
        'sales',
        'repair_jobs',
        'stock_logs',
        'packages',
    ];

    /** @var array<string, string> */
    private array $actorColumns = [
        'quotations' => 'created_by',
        'sales' => 'cashier_id',
        'repair_jobs' => 'technician_id',
        'stock_logs' => 'action_by',
    ];

    public function up(): void
    {
        foreach ($this->tenantOwnedTables as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'tenant_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('tenant_id');
                });
            }
        }

        // Historical/ledger rows must survive staff deletion. The existing
        // foreignId indexes are deliberately retained for actor lookups.
        foreach ($this->actorColumns as $tableName => $columnName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, $columnName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($columnName): void {
                $table->dropForeign([$columnName]);
                $table->unsignedBigInteger($columnName)->nullable()->change();
                $table->foreign($columnName)->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach ($this->actorColumns as $tableName => $columnName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, $columnName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($columnName): void {
                $table->dropForeign([$columnName]);
                $table->foreign($columnName)->references('id')->on('users')->cascadeOnDelete();
            });
        }

        foreach ($this->tenantOwnedTables as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'tenant_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->string('tenant_id')->nullable()->index();
                });
            }
        }
    }
};

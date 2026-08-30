<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection('central')->table('tenant_database_credentials')->exists()) {
            throw new RuntimeException(
                'Credential generation binding requires an empty pre-production credential registry.',
            );
        }

        if (! Schema::connection('central')->hasColumn(
            'tenant_database_credentials',
            'issued_for_run_generation',
        )) {
            Schema::connection('central')->table('tenant_database_credentials', function (Blueprint $table): void {
                $table->unsignedInteger('issued_for_run_generation')
                    ->after('issued_for_attempt_id');
            });
        }
    }

    public function down(): void
    {
        $hasDependents = DB::connection('central')->table('tenant_data_copies')->exists()
            || DB::connection('central')
                ->table('tenant_provisioning_attempts')
                ->whereIn('stage', [
                    'runtime_granted',
                    'admin_created',
                    'data_copied',
                    'verified',
                ])
                ->exists();

        if (DB::connection('central')->table('tenant_database_credentials')->exists()
            || $hasDependents
        ) {
            throw new RuntimeException(
                'Credential generation binding cannot be removed while lifecycle evidence exists.',
            );
        }

        if (Schema::connection('central')->hasColumn(
            'tenant_database_credentials',
            'issued_for_run_generation',
        )) {
            Schema::connection('central')->table('tenant_database_credentials', function (Blueprint $table): void {
                $table->dropColumn('issued_for_run_generation');
            });
        }
    }
};

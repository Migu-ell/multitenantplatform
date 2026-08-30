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
        Schema::connection('central')->create('tenant_schema_deployments', function (Blueprint $table): void {
            $table->string('tenant_id')->primary();
            $table->uuid('provisioning_attempt_id');
            $table->unsignedInteger('run_generation');
            $table->char('migration_content_digest', 64);
            $table->char('schema_fingerprint', 64);
            $table->timestamp('verified_at');
            $table->timestamps();

            $table->foreign(
                ['tenant_id', 'provisioning_attempt_id'],
                'tenant_schema_deployment_attempt_foreign',
            )
                ->references(['tenant_id', 'id'])
                ->on('tenant_provisioning_attempts')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::connection('central')->table('tenant_schema_deployments')->exists()
            || DB::connection('central')->table('tenant_cutover_evidences')->exists()
            || DB::connection('central')
                ->table('tenant_data_copies')
                ->whereNotNull('cutover_evidence_id')
                ->exists()
        ) {
            throw new LogicException('Tenant schema deployment and cutover evidence must be retained.');
        }

        Schema::connection('central')->dropIfExists('tenant_schema_deployments');
    }
};

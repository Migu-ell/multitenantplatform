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
        Schema::connection('central')->create('tenant_cutover_evidences', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id');
            $table->uuid('provisioning_attempt_id');
            $table->unsignedInteger('run_generation');
            $table->unsignedInteger('credential_generation');
            $table->unsignedSmallInteger('evidence_version');
            $table->char('schema_fingerprint', 64);
            $table->char('migration_content_digest', 64);
            $table->string('signing_key_id', 64);
            $table->json('evidence');
            $table->char('digest', 64);
            $table->timestamp('created_at');

            $table->unique(
                ['provisioning_attempt_id', 'run_generation'],
                'tenant_copy_evidence_attempt_run_unique',
            );
            $table->foreign('tenant_id', 'tenant_copy_evidence_tenant_foreign')
                ->references('id')
                ->on('tenants')
                ->restrictOnUpdate()
                ->restrictOnDelete();
            $table->foreign(
                ['tenant_id', 'provisioning_attempt_id'],
                'tenant_copy_evidence_attempt_foreign',
            )
                ->references(['tenant_id', 'id'])
                ->on('tenant_provisioning_attempts')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });

    }

    public function down(): void
    {
        if (Schema::connection('central')->hasTable('tenant_cutover_evidences')
            && DB::connection('central')
                ->table('tenant_cutover_evidences')
                ->exists()
        ) {
            throw new LogicException('Cutover evidence is immutable and must be retained.');
        }

        Schema::connection('central')->dropIfExists('tenant_cutover_evidences');
    }
};

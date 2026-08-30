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
        Schema::connection('central')->table('tenant_data_copies', function (Blueprint $table): void {
            $table->uuid('cutover_evidence_id')->nullable()->after('target_checksums');
            $table->foreign('cutover_evidence_id', 'tenant_data_copy_evidence_foreign')
                ->references('id')
                ->on('tenant_cutover_evidences')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::connection('central')->table('tenant_cutover_evidences')->exists()
            || DB::connection('central')
                ->table('tenant_data_copies')
                ->whereNotNull('cutover_evidence_id')
                ->exists()
        ) {
            throw new LogicException('Cutover evidence is immutable and must be retained.');
        }

        Schema::connection('central')->table('tenant_data_copies', function (Blueprint $table): void {
            $table->dropForeign('tenant_data_copy_evidence_foreign');
            $table->dropColumn('cutover_evidence_id');
        });
    }
};

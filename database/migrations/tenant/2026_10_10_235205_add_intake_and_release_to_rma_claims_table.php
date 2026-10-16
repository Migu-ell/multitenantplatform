<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rma_claims', function (Blueprint $table) {
            $table->string('claimant_name')->nullable();
            $table->string('claimant_contact')->nullable();
            $table->string('serial_number')->nullable();
            $table->text('intake_notes')->nullable();
            $table->text('warranty_verification_notes')->nullable();
            $table->timestamp('warranty_verified_at')->nullable();
            $table->uuid('submission_uuid')->nullable()->unique();
            $table->char('submission_payload_hash', 64)->nullable();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        $evidenceFields = [
            'claimant_name', 'claimant_contact', 'serial_number', 'intake_notes',
            'warranty_verification_notes', 'warranty_verified_at',
            'submission_uuid', 'submission_payload_hash', 'released_at', 'released_by',
        ];
        if (Schema::getConnection()->table('rma_claims')->where(function ($query) use ($evidenceFields): void {
            foreach ($evidenceFields as $field) {
                $query->orWhereNotNull($field);
            }
        })->exists()) {
            throw new RuntimeException('Cannot roll back warranty intake while claim evidence or collection records exist.');
        }

        Schema::table('rma_claims', function (Blueprint $table) {
            $table->dropForeign(['released_by']);
            $table->dropUnique(['submission_uuid']);
            $table->dropColumn([
                'claimant_name', 'claimant_contact', 'serial_number', 'intake_notes',
                'warranty_verification_notes', 'warranty_verified_at',
                'submission_uuid', 'submission_payload_hash', 'released_at', 'released_by',
            ]);
        });
    }
};

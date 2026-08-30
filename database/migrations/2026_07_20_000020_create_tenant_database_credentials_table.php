<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->create('tenant_database_credentials', function (Blueprint $table): void {
            $table->string('tenant_id')->primary();
            $table->string('canonical_database_name', 64)->unique();
            $table->char('runtime_account_key', 64)->unique();
            $table->string('runtime_account_host', 255);
            $table->text('runtime_password');
            $table->uuid('issued_for_attempt_id');
            $table->unsignedInteger('credential_generation')->default(1);
            $table->timestamps();

            $table->foreign('tenant_id', 'tenant_db_credentials_tenant_foreign')
                ->references('id')
                ->on('tenants')
                ->restrictOnUpdate()
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'issued_for_attempt_id'], 'tenant_db_credentials_attempt_foreign')
                ->references(['tenant_id', 'id'])
                ->on('tenant_provisioning_attempts')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('tenant_database_credentials');
    }
};

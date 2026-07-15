<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->table('tenants', function (Blueprint $table): void {
            $table->string('business_address')->nullable()->after('phone_number');
            $table->string('username', 50)->nullable()->after('business_address');
            $table->string('requested_status', 16)->default('active')->after('status');
            $table->text('provisioning_error')->nullable()->after('requested_status');
            $table->timestamp('provisioning_failed_at')->nullable()->after('provisioning_error');
            $table->timestamp('provisioned_at')->nullable()->after('provisioning_failed_at');
        });
    }

    public function down(): void
    {
        Schema::connection('central')->table('tenants', function (Blueprint $table): void {
            $table->dropColumn([
                'business_address',
                'username',
                'requested_status',
                'provisioning_error',
                'provisioning_failed_at',
                'provisioned_at',
            ]);
        });
    }
};

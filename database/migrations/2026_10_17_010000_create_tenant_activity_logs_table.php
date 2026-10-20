<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->create('tenant_activity_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('actor_name');
            $table->string('actor_role', 32);
            $table->string('category', 32);
            $table->string('action', 100);
            $table->string('route_name', 128);
            $table->string('outcome', 32);
            $table->json('details')->nullable();
            $table->timestamp('occurred_at', 3);
            $table->index(['tenant_id', 'occurred_at']);
            $table->index(['category', 'occurred_at']);
            $table->index(['actor_role', 'occurred_at']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('tenant_activity_logs');
    }
};

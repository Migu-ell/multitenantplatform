<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->create('backup_runs', function (Blueprint $table): void {
            $table->string('id', 80)->primary();
            $table->enum('kind', ['full', 'binlog', 'restore_drill']);
            $table->enum('state', ['running', 'complete', 'failed']);
            $table->char('manifest_sha256', 64)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['kind', 'state', 'finished_at']);
        });

        Schema::connection('central')->create('backup_artifacts', function (Blueprint $table): void {
            $table->id();
            $table->string('backup_run_id', 80);
            $table->string('kind', 32);
            $table->string('repository_snapshot_id', 128)->nullable();
            $table->string('path', 512);
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->timestamps();
            $table->foreign('backup_run_id')->references('id')->on('backup_runs')->cascadeOnDelete();
            $table->unique(['backup_run_id', 'path']);
        });

        Schema::connection('central')->create('restore_drills', function (Blueprint $table): void {
            $table->id();
            $table->string('backup_run_id', 80)->nullable();
            $table->enum('state', ['running', 'complete', 'failed']);
            $table->timestamp('target_utc')->nullable();
            $table->json('verification')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->foreign('backup_run_id')->references('id')->on('backup_runs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('restore_drills');
        Schema::connection('central')->dropIfExists('backup_artifacts');
        Schema::connection('central')->dropIfExists('backup_runs');
    }
};

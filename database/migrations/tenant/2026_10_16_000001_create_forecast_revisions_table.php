<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forecast_revisions', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->uuid('revision');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forecast_revisions');
    }
};

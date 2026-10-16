<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('legacy_product_mappings', function (Blueprint $table): void {
            $table->id();
            $table->string('source_system', 64);
            $table->string('source_product_id', 191);
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('source_sku', 191);
            $table->timestamps();
            $table->unique(['source_system', 'source_product_id'], 'legacy_product_identity_unique');
        });
        Schema::create('historical_sales', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('historical_import_batches');
            $table->string('source_system', 64);
            $table->string('source_sale_id', 191);
            $table->char('payload_sha256', 64);
            $table->timestamp('sold_at')->index();
            $table->string('source_timestamp', 64);
            $table->char('currency', 3);
            $table->decimal('total', 18, 4)->nullable();
            $table->json('financials')->nullable();
            $table->timestamps();
            $table->unique(['source_system', 'source_sale_id'], 'historical_sale_identity_unique');
        });
        Schema::create('historical_sale_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('historical_sale_id')->constrained('historical_sales');
            $table->string('source_system', 64);
            $table->string('source_line_id', 191);
            $table->string('source_product_id', 191)->nullable();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('sku', 191)->nullable();
            $table->string('name');
            $table->decimal('quantity', 18, 4);
            $table->string('uom', 64)->nullable();
            $table->decimal('unit_price', 18, 4)->nullable();
            $table->decimal('price', 18, 4)->nullable();
            $table->decimal('line_total', 18, 4)->nullable();
            $table->string('mapping_status', 32);
            $table->string('eligibility_reason', 32)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['source_system', 'source_line_id'], 'historical_line_identity_unique');
            $table->index(['product_id', 'historical_sale_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('historical_sale_items');
        Schema::dropIfExists('historical_sales');
        Schema::dropIfExists('legacy_product_mappings');
    }
};

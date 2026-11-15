<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->boolean('tracks_expiry')->default(false));
        Schema::create('stock_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('parent_delivery_id')->nullable()->constrained('stock_deliveries')->restrictOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('received_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->string('lot_code', 100)->nullable();
            $table->unsignedInteger('initial_quantity');
            $table->unsignedInteger('remaining_quantity');
            $table->string('source', 40);
            $table->boolean('clearance_review')->default(false);
            $table->timestamps();
            $table->index(['product_id', 'remaining_quantity']);
            $table->index('expires_on');
        });
        Schema::create('stock_delivery_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_delivery_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_log_id')->constrained()->restrictOnDelete();
            $table->integer('quantity');
            $table->timestamps();
            $table->unique(['stock_delivery_id', 'stock_log_id']);
        });
        DB::table('products')->where('tracks_stock', true)->where('stock', '>', 0)->orderBy('id')->chunkById(500, function ($products) {
            foreach ($products as $product) {
                DB::table('stock_deliveries')->insert([
                    'product_id' => $product->id, 'initial_quantity' => $product->stock,
                    'remaining_quantity' => $product->stock, 'source' => 'legacy_opening',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        if (DB::table('stock_delivery_movements')->exists()
            || DB::table('stock_deliveries')->where('source', '!=', 'legacy_opening')->exists()
            || DB::table('stock_deliveries')->whereNotNull('received_on')->orWhereNotNull('expires_on')->orWhereNotNull('lot_code')->exists()
            || DB::table('stock_deliveries')->whereNotNull('verified_by')->orWhereNotNull('parent_delivery_id')->orWhere('clearance_review', true)->exists()
            || DB::table('stock_deliveries')->whereColumn('initial_quantity', '!=', 'remaining_quantity')->exists()
            || DB::table('products')->where('tracks_expiry', true)->exists()) {
            throw new RuntimeException('Delivery history or verified dates exist. Preserve the ledger and use a forward migration.');
        }
        Schema::dropIfExists('stock_delivery_movements');
        Schema::dropIfExists('stock_deliveries');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('tracks_expiry'));
    }
};

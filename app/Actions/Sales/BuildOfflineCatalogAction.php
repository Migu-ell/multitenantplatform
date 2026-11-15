<?php

declare(strict_types=1);

namespace App\Actions\Sales;

use App\Models\Product;
use App\Support\Sales\ProductSaleIdentity;
use App\Support\Sales\TenantSalesTax;

final class BuildOfflineCatalogAction
{
    public function __construct(
        private readonly TenantSalesTax $tenantSalesTax,
    ) {}

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{generated_at: string, version: string, tax_basis_points: int}}
     */
    public function execute(): array
    {
        $taxBasisPoints = $this->tenantSalesTax->currentBasisPoints();
        $products = Product::query()
            ->where('is_active', true)
            ->where('is_draft', false)
            ->with(['stockDeliveries' => fn ($query) => $query->where('remaining_quantity', '>', 0)->orderBy('expires_on')->orderBy('received_on')->orderBy('id')])
            ->orderBy('id')
            ->get(['id', 'name', 'sku', 'uom', 'price', 'stock', 'tracks_stock', 'tracks_expiry', 'warranty_days', 'updated_at'])
            ->map(static fn (Product $product): array => [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'sku' => $product->sku === null ? null : (string) $product->sku,
                'uom' => $product->uom,
                'identity_version' => ProductSaleIdentity::version($product),
                'price' => (string) $product->price,
                'stock' => (int) $product->stock,
                'tracks_stock' => $product->tracks_stock,
                'tracks_expiry' => (bool) $product->tracks_expiry,
                'stock_deliveries' => self::deliveries($product),
                'warranty_days' => (int) $product->warranty_days,
                'updated_at' => $product->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'data' => $products,
            'meta' => [
                'generated_at' => now()->toIso8601String(),
                'version' => hash('sha256', json_encode([$products, $taxBasisPoints], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
                'tax_basis_points' => $taxBasisPoints,
            ],
        ];
    }

    public static function deliveries(Product $product): array
    {
        return $product->stockDeliveries->map(static fn ($delivery): array => [
            'id' => (int) $delivery->id,
            'received_on' => $delivery->received_on?->toDateString(),
            'expires_on' => $delivery->expires_on?->toDateString(),
            'lot_code' => $delivery->lot_code,
            'remaining_quantity' => (int) $delivery->remaining_quantity,
            'source' => $delivery->source,
        ])->values()->all();
    }
}

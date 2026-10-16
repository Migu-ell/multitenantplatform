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
            ->orderBy('id')
            ->get(['id', 'name', 'sku', 'uom', 'price', 'stock', 'tracks_stock', 'warranty_days', 'updated_at'])
            ->map(static fn (Product $product): array => [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'sku' => $product->sku === null ? null : (string) $product->sku,
                'uom' => $product->uom,
                'identity_version' => ProductSaleIdentity::version($product),
                'price' => (string) $product->price,
                'stock' => (int) $product->stock,
                'tracks_stock' => $product->tracks_stock,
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
}

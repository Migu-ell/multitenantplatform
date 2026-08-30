<?php

declare(strict_types=1);

namespace App\Actions\Sales;

use App\Models\Product;

final class BuildOfflineCatalogAction
{
    /**
     * @return array{data: list<array<string, mixed>>, meta: array{generated_at: string, version: string}}
     */
    public function execute(): array
    {
        $products = Product::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'sku', 'price', 'stock', 'updated_at'])
            ->map(static fn (Product $product): array => [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'sku' => $product->sku === null ? null : (string) $product->sku,
                'price' => (string) $product->price,
                'stock' => (int) $product->stock,
                'updated_at' => $product->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'data' => $products,
            'meta' => [
                'generated_at' => now()->toIso8601String(),
                'version' => hash('sha256', json_encode($products, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            ],
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Sales;

use App\Models\Product;

final class ProductSaleIdentity
{
    public static function version(Product $product): string
    {
        $identity = [
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'uom' => $product->uom,
        ];
        if ($product->warranty_days > 0) {
            $identity['warranty_days'] = (int) $product->warranty_days;
        }
        if (! $product->tracks_stock) {
            $identity['tracks_stock'] = false;
        }
        if ($product->tracks_expiry) {
            $identity['tracks_expiry'] = true;
        }

        return 'v1:'.hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}

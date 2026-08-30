<?php

namespace App\ValueObjects\Imports;

final readonly class CanonicalInventoryProduct
{
    public function __construct(
        public int $sourceRow,
        public ?string $sku,
        public string $name,
        public string $price,
        public ?string $category,
        public string $cost,
        public int $openingStock,
        public int $lowStockThreshold,
        public ?string $uom,
        public ?string $altUom,
        public string $altFactor,
        public ?string $altPrice,
    ) {}
}

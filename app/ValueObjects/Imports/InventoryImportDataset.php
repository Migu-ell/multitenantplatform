<?php

namespace App\ValueObjects\Imports;

final readonly class InventoryImportDataset
{
    /**
     * @param  list<string>  $headers
     * @param  array<string, int>  $mapping
     * @param  list<string>  $categories
     * @param  list<CanonicalInventoryProduct>  $products
     * @param  list<InventoryImportRowError>  $errors
     */
    public function __construct(
        public string $format,
        public array $headers,
        public array $mapping,
        public array $categories,
        public array $products,
        public array $errors,
        public int $sourceRowCount,
    ) {}

    public function isValid(): bool
    {
        return $this->errors === [];
    }
}

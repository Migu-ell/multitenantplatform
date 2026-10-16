<?php

namespace App\Services\HistoricalImports;

use App\ValueObjects\Imports\CanonicalInventoryProduct;

final readonly class HistoricalImportDataset
{
    /**
     * @param  list<array<string, mixed>>  $records
     * @param  list<CanonicalInventoryProduct>  $products
     * @param  list<array{row:int,field:string,code:string}>  $errors
     */
    public function __construct(
        public string $kind,
        public string $format,
        public array $records,
        public array $products,
        public array $errors,
        public int $sourceRows,
    ) {}

    public function isValid(): bool
    {
        return $this->errors === [] && $this->records !== [];
    }
}

<?php

namespace App\ValueObjects\Imports;

final readonly class InventoryHeaderMapping
{
    /**
     * @param  array<string, int>  $columns
     * @param  list<InventoryImportRowError>  $errors
     */
    public function __construct(
        public array $columns,
        public array $errors,
    ) {}
}

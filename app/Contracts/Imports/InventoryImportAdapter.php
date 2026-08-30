<?php

namespace App\Contracts\Imports;

use App\ValueObjects\Imports\InventoryImportDataset;
use App\ValueObjects\Imports\InventoryImportSource;

interface InventoryImportAdapter
{
    public function supports(InventoryImportSource $source): bool;

    /**
     * @param  array<string, string>  $explicitMapping
     */
    public function parse(InventoryImportSource $source, array $explicitMapping = []): InventoryImportDataset;
}

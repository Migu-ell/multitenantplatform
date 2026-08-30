<?php

namespace App\Services\Imports\Adapters;

use App\Contracts\Imports\InventoryImportAdapter;
use App\Services\Imports\CanonicalInventoryDatasetFactory;
use App\Services\Imports\Readers\SafeXlsxInventoryReader;
use App\ValueObjects\Imports\InventoryImportDataset;
use App\ValueObjects\Imports\InventoryImportSource;

final class XlsxInventoryImportAdapter implements InventoryImportAdapter
{
    public function __construct(
        private readonly SafeXlsxInventoryReader $reader,
        private readonly CanonicalInventoryDatasetFactory $datasetFactory,
    ) {}

    public function supports(InventoryImportSource $source): bool
    {
        return $source->extension === 'xlsx';
    }

    public function parse(InventoryImportSource $source, array $explicitMapping = []): InventoryImportDataset
    {
        return $this->datasetFactory->fromTabular('xlsx', $this->reader->read($source), $explicitMapping);
    }
}

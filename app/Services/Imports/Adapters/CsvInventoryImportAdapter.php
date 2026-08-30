<?php

namespace App\Services\Imports\Adapters;

use App\Contracts\Imports\InventoryImportAdapter;
use App\Services\Imports\CanonicalInventoryDatasetFactory;
use App\Services\Imports\Readers\SafeCsvInventoryReader;
use App\ValueObjects\Imports\InventoryImportDataset;
use App\ValueObjects\Imports\InventoryImportSource;

final class CsvInventoryImportAdapter implements InventoryImportAdapter
{
    public function __construct(
        private readonly SafeCsvInventoryReader $reader,
        private readonly CanonicalInventoryDatasetFactory $datasetFactory,
    ) {}

    public function supports(InventoryImportSource $source): bool
    {
        return $source->extension === 'csv';
    }

    public function parse(InventoryImportSource $source, array $explicitMapping = []): InventoryImportDataset
    {
        return $this->datasetFactory->fromTabular('csv', $this->reader->read($source), $explicitMapping);
    }
}

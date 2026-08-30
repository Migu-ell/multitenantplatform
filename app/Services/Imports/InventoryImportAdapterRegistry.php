<?php

namespace App\Services\Imports;

use App\Contracts\Imports\InventoryImportAdapter;
use App\Exceptions\Imports\InventoryImportException;
use App\Services\Imports\Adapters\CessnetSqlInventoryImportAdapter;
use App\Services\Imports\Adapters\CsvInventoryImportAdapter;
use App\Services\Imports\Adapters\XlsxInventoryImportAdapter;
use App\ValueObjects\Imports\InventoryImportSource;

final class InventoryImportAdapterRegistry
{
    /** @var list<InventoryImportAdapter> */
    private array $adapters;

    public function __construct(
        CsvInventoryImportAdapter $csv,
        XlsxInventoryImportAdapter $xlsx,
        CessnetSqlInventoryImportAdapter $cessnet,
    ) {
        $this->adapters = [$csv, $xlsx, $cessnet];
    }

    public function for(InventoryImportSource $source): InventoryImportAdapter
    {
        foreach ($this->adapters as $adapter) {
            if ($adapter->supports($source)) {
                return $adapter;
            }
        }

        throw InventoryImportException::for('unsupported_format');
    }

    /** @return list<string> */
    public function supportedExtensions(): array
    {
        return ['csv', 'xlsx', 'sql', 'txt'];
    }
}

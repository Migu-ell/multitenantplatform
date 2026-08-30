<?php

namespace App\Services\Imports\Readers;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

final readonly class BoundedWorksheetReadFilter implements IReadFilter
{
    public function __construct(
        private string $worksheet,
        private int $maximumRow,
        private int $maximumColumn,
    ) {}

    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
    {
        return $worksheetName === $this->worksheet
            && $row <= $this->maximumRow
            && Coordinate::columnIndexFromString($columnAddress) <= $this->maximumColumn;
    }
}

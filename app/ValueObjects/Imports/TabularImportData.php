<?php

namespace App\ValueObjects\Imports;

final readonly class TabularImportData
{
    /**
     * @param  list<string>  $headers
     * @param  list<array{row: int, values: list<string|null>}>  $rows
     */
    public function __construct(
        public array $headers,
        public array $rows,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Exceptions\Imports\InventoryImportException;
use App\Services\Imports\Readers\SafeCsvInventoryReader;
use App\Services\Imports\Readers\SafeXlsxInventoryReader;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Http\UploadedFile;

final class ProductImportTemplate
{
    public const HEADERS = [
        'sku', 'name', 'price', 'category', 'opening_stock',
        'low_stock_threshold', 'uom',
    ];

    private const REQUIRED = ['sku', 'name', 'price'];

    public function __construct(
        private readonly SafeCsvInventoryReader $csv,
        private readonly SafeXlsxInventoryReader $xlsx,
    ) {}

    /** @return array{mapping: array<string, string>, worksheet: string|null} */
    public function inspect(UploadedFile $upload): array
    {
        $path = $upload->getRealPath();
        if (! is_string($path)) {
            throw InventoryImportException::for('file_unreadable');
        }

        $source = new InventoryImportSource($path, $upload->getClientOriginalName(), dirname($path));
        if (! in_array($source->extension, ['csv', 'xlsx'], true)) {
            throw InventoryImportException::for('unsupported_format');
        }

        $worksheet = $source->extension === 'xlsx'
            ? ($this->xlsx->worksheetNames($source)[0] ?? null)
            : null;
        $data = $source->extension === 'xlsx'
            ? $this->xlsx->read(new InventoryImportSource($path, $upload->getClientOriginalName(), dirname($path), $worksheet))
            : $this->csv->read($source);

        $headers = $data->headers;
        if (count($headers) !== count(array_unique($headers))
            || array_diff(self::REQUIRED, $headers) !== []
            || array_diff($headers, self::HEADERS) !== []
        ) {
            throw InventoryImportException::for('invalid_template_headers');
        }

        return [
            'mapping' => array_combine($headers, $headers),
            'worksheet' => $worksheet,
        ];
    }
}
